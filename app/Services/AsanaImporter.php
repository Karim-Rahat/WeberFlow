<?php

namespace App\Services;

use App\Models\AsanaSync;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Project;
use App\Models\ProjectSection;
use App\Models\Tag;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use App\Models\Workspace;
use Closure;
use finfo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Copies Asana projects into a WeberFlow workspace, one task at a time, recording its place on an
 * {@see AsanaSync} so a later call carries on where the last one stopped.
 *
 * Records that already match Asana are left alone: existing comments and attachments are never
 * rewritten, and a task is only saved when a field differs. A dry run walks the same path but only
 * counts what an import would add or change.
 */
class AsanaImporter
{
    public const PROJECT_FIELDS = 'name,notes,archived,privacy_setting,start_on,due_on,created_at,current_status_update.status_type,team.gid,team.name';

    private const STORY_FIELDS = 'resource_subtype,text,created_at,created_by.email,created_by.name,created_by.photo.image_128x128';

    private const ATTACHMENT_FIELDS = 'name,download_url,host,created_at';

    /** Tasks whose comments, files and subtasks are fetched together. */
    private const BATCH_SIZE = 15;

    private const TASK_FIELDS = 'name,notes,completed,completed_at,created_at,due_on,start_on,resource_subtype,approval_status,num_subtasks,assignee.email,assignee.name,assignee.photo.image_128x128,created_by.email,created_by.name,created_by.photo.image_128x128,tags.name,tags.color,memberships.project.gid,memberships.section.gid,memberships.section.name,dependencies.gid,dependents.gid,custom_fields.name,custom_fields.display_value';

    /** Titles listed per project in a dry run's report. */
    private const SAMPLE_SIZE = 25;

    private AsanaSync $sync;

    private Workspace $workspace;

    private User $owner;

    /** @var Collection<string, User> */
    private Collection $membersByEmail;

    /** @var array<string, string> Asana people without a WeberFlow account, by name */
    private array $unmatchedPeople = [];

    /** @var array<string, mixed> Counts for the project being read */
    private array $stats = [];

    /** @var array<string, list<array<string, mixed>>> Collections fetched ahead, by request key */
    private array $prefetched = [];

    public function __construct(private readonly AsanaClient $asana) {}

    /**
     * Work through the sync until it finishes, is cancelled, or $seconds have passed.
     *
     * @param  Closure(array<string, mixed>): void|null  $onProjectDone  receives each finished project's counts
     * @return bool true when nothing is left to do
     */
    public function advance(AsanaSync $sync, ?float $seconds = null, ?Closure $onProjectDone = null): bool
    {
        $deadline = $seconds === null ? null : microtime(true) + $seconds;
        $this->begin($sync);

        $sync->forceFill(['status' => 'running', 'started_at' => $sync->started_at ?? now(), 'error' => null])->save();
        $sync->projects ??= $this->listProjects();
        $sync->save();

        while ($sync->project_index < count($sync->projects)) {
            if ($this->cancelled()) {
                return true;
            }

            $asanaProject = $sync->projects[$sync->project_index];

            if (in_array((string) $asanaProject['gid'], $this->skippedProjects(), true)) {
                $this->finishProject(['gid' => $asanaProject['gid'], 'name' => $asanaProject['name'], 'skipped' => true], $onProjectDone);

                continue;
            }

            if (! $this->readProject($asanaProject, $deadline)) {
                return false;
            }

            $this->finishProject($this->stats, $onProjectDone);
        }

        $sync->forceFill(['status' => 'completed', 'finished_at' => now()])->save();

        return true;
    }

    /**
     * Bring over only the Asana teams behind the projects this workspace imports, with their members,
     * leaving projects and tasks for a full import.
     */
    public function importTeams(AsanaSync $sync): void
    {
        $this->begin($sync);
        $sync->forceFill(['status' => 'running', 'started_at' => now()])->save();
        $sync->projects ??= $this->listProjects();

        collect($sync->projects)
            ->reject(fn (array $project): bool => in_array((string) $project['gid'], $this->skippedProjects(), true))
            ->pluck('team')
            ->filter(fn (mixed $team): bool => isset($team['gid']))
            ->unique('gid')
            ->each(fn (array $team) => $this->team($team));

        // Projects already here get Asana's sharing too; new ones get it when a full import brings them over.
        $shares = ['shares_new' => 0, 'shares_changed' => 0];
        $imported = Project::query()->where('workspace_id', $this->workspace->id)->whereNotNull('asana_gid')->get()->keyBy('asana_gid');

        foreach ($sync->projects as $asanaProject) {
            $project = $imported->get((string) $asanaProject['gid']);

            if ($project && ! in_array((string) $asanaProject['gid'], $this->skippedProjects(), true)) {
                $this->stats = $this->emptyStats($asanaProject);
                $this->sharing((string) $asanaProject['gid'], $project);
                $shares['shares_new'] += $this->stats['shares_new'];
                $shares['shares_changed'] += $this->stats['shares_changed'];
            }
        }

        $sync->summary = [...($sync->summary ?? []), 'sharing' => $shares];

        Project::query()
            ->where('workspace_id', $this->workspace->id)
            ->whereNull('team_id')
            ->whereIn('asana_gid', collect($sync->projects)->filter(fn (array $project): bool => isset($project['team']['gid']))->pluck('gid')->map(fn (mixed $gid): string => (string) $gid))
            ->get()
            ->each(function (Project $project) use ($sync): void {
                $teamGid = collect($sync->projects)->firstWhere('gid', $project->asana_gid)['team']['gid'] ?? null;
                $teamId = Team::query()->where('workspace_id', $this->workspace->id)->where('asana_gid', $teamGid)->value('id');

                if ($teamId && ! $this->sync->dry_run) {
                    $project->forceFill(['team_id' => $teamId])->save();
                }
            });

        $sync->forceFill(['status' => 'completed', 'project_index' => count($sync->projects), 'unmatched_people' => $this->unmatchedPeople, 'finished_at' => now()])->save();
    }

    private function begin(AsanaSync $sync): void
    {
        $this->sync = $sync;
        $this->workspace = $sync->workspace;
        $this->owner = $sync->user;
        $this->membersByEmail = $this->workspace->members()->get()->keyBy(fn (User $member): string => Str::lower($member->email));

        // Someone who used another address in Asana, such as a .co.uk one, still matches their account.
        foreach ($this->workspace->settings['asana_email_aliases'] ?? [] as $alias => $email) {
            if ($member = $this->membersByEmail->get(Str::lower($email))) {
                $this->membersByEmail->put(Str::lower($alias), $member);
            }
        }

        $this->unmatchedPeople = $sync->unmatched_people ?? [];
    }

    /**
     * The Asana project ids this workspace leaves out, plus any the run itself was told to skip.
     *
     * @return list<string>
     */
    public function skippedProjects(): array
    {
        return array_values(array_unique(array_map('strval', [
            ...($this->workspace->fresh()->settings['asana_skipped_projects'] ?? []),
            ...($this->sync->options['skip'] ?? []),
        ])));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listProjects(): array
    {
        $options = $this->sync->options ?? [];

        if (($options['only'] ?? []) !== []) {
            return array_map(fn (string $gid): array => $this->asana->get("/projects/{$gid}", ['opt_fields' => self::PROJECT_FIELDS]), $options['only']);
        }

        $workspaceIds = ($options['asana_workspace'] ?? null)
            ? [$options['asana_workspace']]
            : array_column($this->asana->all('/workspaces'), 'gid');
        $projects = [];

        foreach ($workspaceIds as $workspaceId) {
            $query = ['workspace' => $workspaceId, 'opt_fields' => self::PROJECT_FIELDS];

            if (! ($options['archived'] ?? true)) {
                $query['archived'] = 'false';
            }

            array_push($projects, ...$this->asana->all('/projects', $query));
        }

        return array_values(array_filter($projects, fn (array $project): bool => isset($project['gid'], $project['name'])));
    }

    /**
     * Read one project from the task the sync reached. Returns false when the deadline stops it part-way.
     *
     * @param  array<string, mixed>  $asanaProject
     */
    private function readProject(array $asanaProject, ?float $deadline): bool
    {
        $sync = $this->sync;
        $this->stats = (($sync->results ?? [])[$asanaProject['gid']] ?? []) + $this->emptyStats($asanaProject);
        $project = $this->project($asanaProject);
        $sectionIds = $this->sections($asanaProject['gid'], $project);

        if ($sync->task_index === 0) {
            $this->sharing($asanaProject['gid'], $project);
        }

        $tasks = $this->asana->all('/tasks', ['project' => $asanaProject['gid'], 'opt_fields' => self::TASK_FIELDS]);
        $sync->task_count = count($tasks);

        for ($position = $sync->task_index; $position < count($tasks); $position++) {
            if (($position - $sync->task_index) % self::BATCH_SIZE === 0) {
                $this->prefetch(array_slice($tasks, $position, self::BATCH_SIZE));
            }

            $asanaTask = $tasks[$position];
            $asanaSection = collect($asanaTask['memberships'] ?? [])->firstWhere('project.gid', $asanaProject['gid'])['section'] ?? null;
            $sectionId = $this->sectionFor($asanaSection, $project, $sectionIds);

            $this->readTask($asanaTask, $project, $sectionId, null, $position);

            $sync->task_index = $position + 1;
            $sync->results = $this->withResult($this->stats);
            $sync->unmatched_people = $this->unmatchedPeople;
            $sync->save();

            if ($deadline !== null && microtime(true) >= $deadline && $position + 1 < count($tasks)) {
                return false;
            }

            if ($position % 10 === 9 && $this->cancelled()) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $stats
     * @param  Closure(array<string, mixed>): void|null  $onProjectDone
     */
    private function finishProject(array $stats, ?Closure $onProjectDone): void
    {
        $this->sync->forceFill([
            'results' => $this->withResult($stats),
            'unmatched_people' => $this->unmatchedPeople,
            'project_index' => $this->sync->project_index + 1,
            'task_index' => 0,
            'task_count' => 0,
        ])->save();

        if ($onProjectDone) {
            $onProjectDone($stats);
        }
    }

    /**
     * Put a finished project's counts on the sync's results. Asana ids are numeric, so the results are
     * set by key: spreading them into a new array would renumber them.
     *
     * @param  array<string, mixed>  $stats
     * @return array<string, array<string, mixed>>
     */
    private function withResult(array $stats): array
    {
        $results = $this->sync->results ?? [];
        $results[$stats['gid']] = $stats;

        return $results;
    }

    /**
     * Fetch the comments, files and subtasks of several tasks at once, ready for {@see fetch()}.
     *
     * @param  list<array<string, mixed>>  $asanaTasks
     */
    private function prefetch(array $asanaTasks): void
    {
        $requests = [];

        foreach ($asanaTasks as $asanaTask) {
            $gid = $asanaTask['gid'];

            if (array_key_exists("stories:{$gid}", $this->prefetched) || array_key_exists("attachments:{$gid}", $this->prefetched)) {
                continue;
            }

            if ($this->sync->options['comments'] ?? true) {
                $requests["stories:{$gid}"] = ["/tasks/{$gid}/stories", ['opt_fields' => self::STORY_FIELDS]];
            }

            if ($this->sync->options['attachments'] ?? true) {
                $requests["attachments:{$gid}"] = ['/attachments', ['parent' => $gid, 'opt_fields' => self::ATTACHMENT_FIELDS]];
            }

            if (($asanaTask['num_subtasks'] ?? 0) > 0) {
                $requests["subtasks:{$gid}"] = ["/tasks/{$gid}/subtasks", ['opt_fields' => self::TASK_FIELDS]];
            }
        }

        $subtasks = [];

        foreach ($requests === [] ? [] : $this->asana->allConcurrently($requests) as $key => $items) {
            $this->prefetched[$key] = $items;

            if (str_starts_with($key, 'subtasks:')) {
                array_push($subtasks, ...$items);
            }
        }

        // Subtasks found here are fetched in the next round, so the whole tree comes down in a few rounds.
        foreach (array_chunk($subtasks, self::BATCH_SIZE) as $batch) {
            $this->prefetch($batch);
        }
    }

    /**
     * A collection fetched ahead by {@see prefetch()}, or fetched now when it was not.
     *
     * @param  array<string, scalar>  $query
     * @return list<array<string, mixed>>
     */
    private function fetch(string $key, string $path, array $query): array
    {
        if (! array_key_exists($key, $this->prefetched)) {
            return $this->asana->all($path, $query);
        }

        $items = $this->prefetched[$key];
        unset($this->prefetched[$key]);

        return $items;
    }

    private function cancelled(): bool
    {
        if ($this->sync->newQuery()->whereKey($this->sync->id)->value('status') !== 'cancelling') {
            return false;
        }

        $this->sync->forceFill(['status' => 'cancelled', 'finished_at' => now()])->save();

        return true;
    }

    /**
     * @param  array<string, mixed>  $asanaProject
     */
    private function project(array $asanaProject): Project
    {
        $project = Project::query()->firstOrNew(['workspace_id' => $this->workspace->id, 'asana_gid' => (string) $asanaProject['gid']]);
        $project->fill([
            'owner_id' => $project->owner_id ?? $this->owner->id,
            'name' => Str::limit($asanaProject['name'] ?: 'Untitled project', 250, ''),
            'description' => $asanaProject['notes'] ?? null ?: null,
            'status' => $this->projectStatus($asanaProject),
            'privacy' => ($asanaProject['privacy_setting'] ?? 'public_to_workspace') === 'public_to_workspace' ? 'workspace' : 'private',
            'start_date' => $asanaProject['start_on'] ?? null,
            'due_date' => $asanaProject['due_on'] ?? null,
        ]);
        $team = $this->team($asanaProject['team'] ?? null);

        // A team picked in WeberFlow stays; one is only filled in where the project has none.
        if ($project->team_id === null && $team?->exists) {
            $project->team_id = $team->id;
        }

        // Counted once, on the first visit, so a resumed run does not count the project again.
        if ($this->sync->task_index === 0) {
            $this->stats['project'] = $project->exists ? ($project->isDirty() ? 'changed' : 'unchanged') : 'new';
        }

        if (! $this->sync->dry_run && ($project->isDirty() || ! $project->exists)) {
            $this->keepCreatedAt($project, $asanaProject['created_at'] ?? null);
            $project->save();
        }

        return $project;
    }

    /**
     * @return array<string, int|null> Asana section id => WeberFlow section id (null in a dry run of a new section)
     */
    private function sections(string $asanaProjectId, Project $project): array
    {
        $sectionIds = [];

        foreach ($this->asana->all("/projects/{$asanaProjectId}/sections", ['opt_fields' => 'name']) as $position => $asanaSection) {
            $section = $project->exists
                ? ProjectSection::query()->firstOrNew(['project_id' => $project->id, 'asana_gid' => $asanaSection['gid']])
                : new ProjectSection;
            $section->fill(['name' => Str::limit($asanaSection['name'] ?: 'Untitled section', 250, ''), 'position' => $position]);
            $sectionIds[$asanaSection['gid']] = $this->saveSection($section, $project);
        }

        return $sectionIds;
    }

    /**
     * Asana sometimes lists no sections for a project whose tasks still sit in them: create those from the task.
     *
     * @param  array<string, mixed>|null  $asanaSection
     * @param  array<string, int|null>  $sectionIds
     */
    private function sectionFor(?array $asanaSection, Project $project, array &$sectionIds): ?int
    {
        $sectionGid = $asanaSection['gid'] ?? null;

        if ($sectionGid === null) {
            return null;
        }

        if (! array_key_exists($sectionGid, $sectionIds)) {
            $section = $project->exists
                ? ProjectSection::query()->firstOrNew(['project_id' => $project->id, 'asana_gid' => $sectionGid])
                : new ProjectSection;

            if (! $section->exists) {
                $section->fill(['name' => Str::limit(($asanaSection['name'] ?? '') ?: 'Untitled section', 250, ''), 'position' => (int) $project->sections()->max('position') + 1]);
            }

            $sectionIds[$sectionGid] = $this->saveSection($section, $project);
        }

        return $sectionIds[$sectionGid];
    }

    private function saveSection(ProjectSection $section, Project $project): ?int
    {
        if (! $section->exists && $this->sync->task_index === 0) {
            $this->stats['sections_new']++;
        }

        if (! $this->sync->dry_run && $project->exists && ($section->isDirty() || ! $section->exists)) {
            $section->project_id = $project->id;
            $section->save();
        }

        return $section->id;
    }

    /**
     * @param  array<string, mixed>  $asanaTask
     */
    private function readTask(array $asanaTask, Project $project, ?int $sectionId, ?Task $parent, int $position): void
    {
        $assignee = $this->person($asanaTask['assignee'] ?? null);
        $completed = (bool) ($asanaTask['completed'] ?? false);
        $subtype = $asanaTask['resource_subtype'] ?? 'default_task';

        $task = $project->exists
            ? Task::query()->firstOrNew(['project_id' => $project->id, 'asana_gid' => $asanaTask['gid']])
            : new Task(['asana_gid' => $asanaTask['gid']]);
        $isNew = ! $task->exists;
        $task->fill([
            'workspace_id' => $this->workspace->id,
            'section_id' => $sectionId,
            'creator_id' => $this->person($asanaTask['created_by'] ?? null)?->id ?? $task->creator_id ?? $this->owner->id,
            'assignee_id' => $assignee?->id,
            'parent_id' => $parent?->id,
            'type' => $subtype === 'approval' ? 'approval' : 'task',
            'approval_status' => $subtype === 'approval' && in_array($asanaTask['approval_status'] ?? null, ['approved', 'rejected', 'changes_requested'], true) ? $asanaTask['approval_status'] : null,
            'title' => Str::limit($asanaTask['name'] ?: 'Untitled task', 250, ''),
            'description' => $this->taskDescription($asanaTask, $assignee),
            'status' => $completed ? 'complete' : 'not_started',
            'priority' => $this->priority($asanaTask['custom_fields'] ?? []),
            'start_date' => $asanaTask['start_on'] ?? null,
            'due_date' => $asanaTask['due_on'] ?? null,
            'is_milestone' => $subtype === 'milestone',
            'completed_at' => $completed ? Carbon::parse($asanaTask['completed_at'] ?? 'now') : null,
            'position' => $position,
        ]);
        $changedFields = $isNew ? [] : array_keys($this->meaningfulChanges($task));

        if ($isNew) {
            $this->stats['tasks_new']++;
            $this->sample('new_tasks', $task->title);
        } elseif ($changedFields !== []) {
            $this->stats['tasks_changed']++;
            $this->sample('changed_tasks', $task->title.' ('.implode(', ', array_map(fn (string $field): string => str_replace('_', ' ', $field), $changedFields)).')');
        } else {
            $this->stats['tasks_unchanged']++;
        }

        if (! $this->sync->dry_run && ($isNew || $task->isDirty())) {
            $this->keepCreatedAt($task, $asanaTask['created_at'] ?? null);
            $task->save();
        }

        if (! $this->sync->dry_run && $task->exists) {
            $this->readTags($asanaTask['tags'] ?? [], $task);
        }

        if ($this->sync->options['comments'] ?? true) {
            $this->readComments($asanaTask['gid'], $task);
        }

        if ($this->sync->options['attachments'] ?? true) {
            $this->readAttachments($asanaTask['gid'], $task);
        }

        $this->linkDependencies($asanaTask, $task);

        if (($asanaTask['num_subtasks'] ?? 0) > 0) {
            $subtasks = $this->fetch("subtasks:{$asanaTask['gid']}", "/tasks/{$asanaTask['gid']}/subtasks", ['opt_fields' => self::TASK_FIELDS]);

            foreach (array_chunk($subtasks, self::BATCH_SIZE) as $batch) {
                $this->prefetch($batch);
            }

            foreach ($subtasks as $subPosition => $subtask) {
                $this->readTask($subtask, $project, $sectionId, $task, $subPosition);
            }
        }
    }

    /**
     * Give the task Asana's tags, creating each tag in the workspace once. Tags added in WeberFlow are kept.
     *
     * @param  list<array<string, mixed>>  $asanaTags
     */
    private function readTags(array $asanaTags, Task $task): void
    {
        $tagIds = [];

        foreach ($asanaTags as $asanaTag) {
            $name = Str::limit(trim((string) ($asanaTag['name'] ?? '')), 100, '');

            if ($name === '') {
                continue;
            }

            $tag = Tag::query()->where('workspace_id', $this->workspace->id)->where('asana_gid', $asanaTag['gid'])->first()
                ?? Tag::query()->firstOrNew(['workspace_id' => $this->workspace->id, 'name' => $name]);
            $tag->fill(['name' => $name, 'color' => $asanaTag['color'] ?? $tag->color, 'asana_gid' => $asanaTag['gid']]);

            if ($tag->isDirty()) {
                $tag->save();
            }

            $tagIds[] = $tag->id;
        }

        if ($tagIds !== []) {
            $task->tags()->syncWithoutDetaching($tagIds);
        }
    }

    /**
     * Dirty fields whose value really differs: a date stored as midnight still matches Asana's plain date.
     *
     * @return array<string, mixed>
     */
    private function meaningfulChanges(Task $task): array
    {
        return array_filter(
            $task->getDirty(),
            fn (mixed $value, string $field): bool => ! in_array($field, ['position', 'creator_id'], true)
                && (string) $value !== (string) $task->getOriginal($field)
                && ! ($task->getOriginal($field) instanceof Carbon && $value !== null && $task->getOriginal($field)->eq(Carbon::parse($value))),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    private function readComments(string $asanaTaskId, Task $task): void
    {
        $stories = $this->fetch("stories:{$asanaTaskId}", "/tasks/{$asanaTaskId}/stories", ['opt_fields' => self::STORY_FIELDS]);
        $existing = $task->exists ? Comment::query()->where('task_id', $task->id)->whereNotNull('asana_gid')->pluck('asana_gid')->all() : [];

        foreach ($stories as $story) {
            if (($story['resource_subtype'] ?? null) !== 'comment_added' || blank($story['text'] ?? null) || in_array($story['gid'], $existing, true)) {
                continue;
            }

            $this->stats['comments_new']++;

            if ($this->sync->dry_run || ! $task->exists) {
                continue;
            }

            $author = $this->person($story['created_by'] ?? null);
            $comment = new Comment([
                'workspace_id' => $task->workspace_id,
                'author_id' => $author?->id ?? $this->owner->id,
                'body' => $author ? $story['text'] : sprintf('%s (from Asana): %s', $story['created_by']['name'] ?? 'Someone', $story['text']),
            ]);
            $comment->task_id = $task->id;
            $comment->asana_gid = $story['gid'];
            $this->keepCreatedAt($comment, $story['created_at'] ?? null);
            $comment->save();
        }
    }

    private function readAttachments(string $asanaTaskId, Task $task): void
    {
        $attachments = $this->fetch("attachments:{$asanaTaskId}", '/attachments', ['parent' => $asanaTaskId, 'opt_fields' => self::ATTACHMENT_FIELDS]);
        $existing = $task->exists ? Attachment::query()->where('task_id', $task->id)->whereNotNull('asana_gid')->pluck('asana_gid')->all() : [];
        $disk = config('filesystems.attachments', 'local');

        foreach ($attachments as $asanaAttachment) {
            if (in_array($asanaAttachment['gid'], $existing, true)) {
                continue;
            }

            if (blank($asanaAttachment['download_url'] ?? null)) {
                $this->stats['attachments_unavailable']++;

                continue;
            }

            $this->stats['attachments_new']++;

            if ($this->sync->dry_run || ! $task->exists) {
                continue;
            }

            $name = Str::limit($asanaAttachment['name'] ?: 'attachment', 200, '');
            $contents = $this->asana->download($asanaAttachment['download_url']);
            $path = "workspaces/{$task->workspace_id}/tasks/{$task->id}/asana-{$asanaAttachment['gid']}-".Str::slug(pathinfo($name, PATHINFO_FILENAME)).'.'.Str::lower(pathinfo($name, PATHINFO_EXTENSION) ?: 'bin');
            Storage::disk($disk)->put($path, $contents, 'private');

            $attachment = new Attachment([
                'workspace_id' => $task->workspace_id,
                'task_id' => $task->id,
                'uploader_id' => $this->owner->id,
                'disk' => $disk,
                'path' => $path,
                'name' => $name,
                'mime_type' => (new finfo(FILEINFO_MIME_TYPE))->buffer($contents) ?: 'application/octet-stream',
                'size' => strlen($contents),
                'asana_gid' => $asanaAttachment['gid'],
            ]);
            $this->keepCreatedAt($attachment, $asanaAttachment['created_at'] ?? null);
            $attachment->save();
        }
    }

    /**
     * Link the task to the tasks it waits on and to those waiting on it, whichever of them already exist,
     * so the link is made whichever side is imported first.
     *
     * @param  array<string, mixed>  $asanaTask
     */
    private function linkDependencies(array $asanaTask, Task $task): void
    {
        if ($this->sync->dry_run || ! $task->exists) {
            return;
        }

        $workspaceTasks = fn (array $links): Collection => Task::query()
            ->where('workspace_id', $this->workspace->id)
            ->whereIn('asana_gid', array_column($links, 'gid'))
            ->whereKeyNot($task->id)
            ->pluck('id');

        $predecessorIds = $workspaceTasks($asanaTask['dependencies'] ?? []);

        if ($predecessorIds->isNotEmpty()) {
            $this->stats['dependencies_new'] += count($task->predecessors()->syncWithoutDetaching($predecessorIds->all())['attached']);
        }

        foreach ($workspaceTasks($asanaTask['dependents'] ?? []) as $dependentId) {
            $this->stats['dependencies_new'] += count(Task::query()->find($dependentId)->predecessors()->syncWithoutDetaching([$task->id])['attached']);
        }
    }

    private function sample(string $list, string $title): void
    {
        if (count($this->stats[$list]) < self::SAMPLE_SIZE) {
            $this->stats[$list][] = $title;
        }
    }

    /**
     * @param  array<string, mixed>  $asanaProject
     * @return array<string, mixed>
     */
    private function emptyStats(array $asanaProject): array
    {
        return [
            'gid' => (string) $asanaProject['gid'],
            'name' => $asanaProject['name'],
            'archived' => (bool) ($asanaProject['archived'] ?? false),
            'skipped' => false,
            'project' => 'unchanged',
            'sections_new' => 0,
            'tasks_new' => 0,
            'tasks_changed' => 0,
            'tasks_unchanged' => 0,
            'comments_new' => 0,
            'attachments_new' => 0,
            'attachments_unavailable' => 0,
            'dependencies_new' => 0,
            'shares_new' => 0,
            'shares_changed' => 0,
            'new_tasks' => [],
            'changed_tasks' => [],
        ];
    }

    /**
     * Share the project the way it is shared in Asana: with the same teams and people, at the same level.
     * Sharing added in WeberFlow is kept; Asana's project admins become editors, as the project owner manages it.
     */
    private function sharing(string $projectGid, Project $project): void
    {
        $memberships = $this->asana->all('/memberships', ['parent' => $projectGid, 'opt_fields' => 'access_level,member.name,member.email,member.resource_type,member.photo.image_128x128']);
        $teamRoles = $project->exists ? $project->teams()->pluck('project_teams.role', 'teams.id') : collect();
        $peopleRoles = $project->exists ? $project->members()->pluck('project_members.role', 'users.id') : collect();

        foreach ($memberships as $membership) {
            $role = match ($membership['access_level'] ?? 'editor') {
                'commenter' => 'commenter',
                'viewer' => 'viewer',
                default => 'editor',
            };
            $asanaMember = $membership['member'] ?? [];

            if (($asanaMember['resource_type'] ?? null) === 'team') {
                $team = $this->team($asanaMember);
                $this->share($project, $project->teams(), $team?->exists ? $team->id : null, $teamRoles, $role);
            } elseif (($asanaMember['resource_type'] ?? null) === 'user') {
                $person = $this->person($asanaMember);

                if ($person && $person->id !== $project->owner_id) {
                    $this->share($project, $project->members(), $person->id, $peopleRoles, $role);
                }
            }
        }
    }

    /**
     * Add or update one team's or person's access, counting it either way.
     *
     * @param  Collection<int, string>  $currentRoles
     */
    private function share(Project $project, BelongsToMany $relation, ?int $id, Collection $currentRoles, string $role): void
    {
        $current = $id === null ? null : $currentRoles->get($id);

        if ($current === $role) {
            return;
        }

        $this->stats[$current === null ? 'shares_new' : 'shares_changed']++;

        if ($this->sync->dry_run || $id === null || ! $project->exists) {
            return;
        }

        $current === null
            ? $relation->attach($id, ['role' => $role])
            : $relation->updateExistingPivot($id, ['role' => $role]);
    }

    /**
     * Find the WeberFlow member behind an Asana user, remembering anyone without an account.
     *
     * @param  array<string, mixed>|null  $asanaUser
     */
    private function person(?array $asanaUser): ?User
    {
        if (! $asanaUser) {
            return null;
        }

        $member = $this->membersByEmail->get(Str::lower($asanaUser['email'] ?? ''));

        if (! $member) {
            $this->unmatchedPeople[$asanaUser['name'] ?? $asanaUser['gid']] = $asanaUser['email'] ?? 'no email shared';

            return null;
        }

        $this->photo($member, $asanaUser['photo']['image_128x128'] ?? null);

        return $member;
    }

    /**
     * Bring an Asana team over with the members who have a WeberFlow account, once per run. Existing
     * members keep their role; only people not yet on the team are added. Asana team admins become leads.
     *
     * @param  array<string, mixed>|null  $asanaTeam
     */
    private function team(?array $asanaTeam): ?Team
    {
        if (! isset($asanaTeam['gid'])) {
            return null;
        }

        $gid = (string) $asanaTeam['gid'];
        $name = Str::limit(($asanaTeam['name'] ?? '') ?: 'Untitled team', 250, '');
        $teams = Team::query()->where('workspace_id', $this->workspace->id);
        $team = (clone $teams)->where('asana_gid', $gid)->first()
            ?? (clone $teams)->whereNull('asana_gid')->where('name', $name)->first();
        $summary = $this->sync->summary ?? [];

        if (isset($summary['teams'][$gid])) {
            return $team;
        }

        $isNew = $team === null;

        if (! $this->sync->dry_run) {
            $team ??= new Team(['workspace_id' => $this->workspace->id, 'name' => (clone $teams)->where('name', $name)->exists() ? Str::limit($name, 240, '')." ({$gid})" : $name]);
            $team->asana_gid = $gid;

            // The description is only filled in, never replaced: one written in WeberFlow stays.
            if (blank($team->description)) {
                $team->description = $this->asana->get("/teams/{$gid}", ['opt_fields' => 'description'])['description'] ?? null ?: null;
            }

            $team->save();
        }

        $memberships = $this->asana->all('/team_memberships', ['team' => $gid, 'opt_fields' => 'is_admin,user.name,user.email,user.photo.image_128x128']);
        $onTeam = $team?->exists ? $team->members()->pluck('users.id')->all() : [];
        $added = [];

        foreach ($memberships as $membership) {
            $member = $this->person($membership['user'] ?? null);

            if (! $member || in_array($member->id, $onTeam, true)) {
                continue;
            }

            $onTeam[] = $member->id;
            $added[] = $member->name;

            if (! $this->sync->dry_run) {
                $team->members()->attach($member->id, ['role' => ($membership['is_admin'] ?? false) ? 'lead' : 'member']);
            }
        }

        $summary = $this->sync->summary ?? [];
        $summary['teams'][$gid] = ['gid' => $gid, 'name' => $name, 'status' => $isNew ? 'new' : 'existing', 'members_added' => $added];
        $this->sync->summary = $summary;

        return $team;
    }

    /**
     * Use the person's Asana photo as their avatar when they have none yet.
     */
    private function photo(User $member, ?string $url): void
    {
        $summary = $this->sync->summary ?? [];

        if ($url === null || $member->avatar_path !== null || isset($summary['photos'][$member->id])) {
            return;
        }

        $summary['photos'][$member->id] = $member->name;
        $this->sync->summary = $summary;

        if ($this->sync->dry_run) {
            return;
        }

        try {
            $contents = $this->asana->download($url);
        } catch (Throwable) {
            return;
        }

        $extension = match ((new finfo(FILEINFO_MIME_TYPE))->buffer($contents)) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'image/jpeg' => 'jpg',
            default => null,
        };

        if ($extension === null) {
            return;
        }

        $path = "avatars/{$member->id}-asana.{$extension}";
        Storage::disk('public')->put($path, $contents);
        $member->forceFill(['avatar_path' => $path])->save();
    }

    /**
     * Keep the assignee's name visible when they have no WeberFlow account yet.
     *
     * @param  array<string, mixed>  $asanaTask
     */
    private function taskDescription(array $asanaTask, ?User $assignee): ?string
    {
        $notes = $asanaTask['notes'] ?? '';

        if (! $assignee && isset($asanaTask['assignee']['name'])) {
            $notes = trim("Assigned in Asana to {$asanaTask['assignee']['name']}.\n\n{$notes}");
        }

        return $notes === '' ? null : $notes;
    }

    /**
     * @param  list<array<string, mixed>>  $customFields
     */
    private function priority(array $customFields): string
    {
        $value = Str::lower((string) (collect($customFields)->first(fn (array $field): bool => Str::lower($field['name'] ?? '') === 'priority')['display_value'] ?? ''));

        return in_array($value, ['low', 'medium', 'high', 'urgent'], true) ? $value : 'medium';
    }

    /**
     * @param  array<string, mixed>  $asanaProject
     */
    private function projectStatus(array $asanaProject): string
    {
        return match ($asanaProject['current_status_update']['status_type'] ?? null) {
            'at_risk' => 'at_risk',
            'off_track' => 'off_track',
            'complete' => 'complete',
            default => ($asanaProject['archived'] ?? false) ? 'complete' : 'on_track',
        };
    }

    private function keepCreatedAt(Model $model, ?string $createdAt): void
    {
        if ($createdAt && ! $model->exists) {
            $model->created_at = Carbon::parse($createdAt);
        }
    }
}
