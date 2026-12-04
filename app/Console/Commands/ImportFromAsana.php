<?php

namespace App\Console\Commands;

use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Project;
use App\Models\ProjectSection;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AsanaClient;
use finfo;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

#[Signature('asana:import
    {email : Email of the WeberFlow account that owns the import; its current workspace receives the projects}
    {--project=* : Only import these Asana project ids}
    {--asana-workspace= : Only import from this Asana workspace id}
    {--archived : Include archived Asana projects}
    {--skip-comments : Do not import task comments}
    {--skip-attachments : Do not download task attachments}
    {--from-backup= : Folder of an Asana inventory backup; creates its listed projects without calling Asana}')]
#[Description('Copy projects, sections, tasks, subtasks, comments, attachments and dependencies from Asana')]
class ImportFromAsana extends Command
{
    private const TASK_FIELDS = 'name,notes,completed,completed_at,created_at,due_on,start_on,resource_subtype,approval_status,num_subtasks,assignee.email,assignee.name,memberships.project.gid,memberships.section.gid,memberships.section.name,dependencies.gid,custom_fields.name,custom_fields.display_value';

    private AsanaClient $asana;

    private User $owner;

    private Workspace $workspace;

    /** @var Collection<string, User> */
    private Collection $membersByEmail;

    /** @var array<string, list<int>> Asana task id => WeberFlow task ids */
    private array $taskIds = [];

    /** @var array<int, list<string>> WeberFlow task id => Asana ids of the tasks it waits on */
    private array $pendingDependencies = [];

    /** @var array<string, string> Asana people without a WeberFlow account, by name */
    private array $unmatchedPeople = [];

    /** @var array<string, int> */
    private array $totals = ['projects' => 0, 'sections' => 0, 'tasks' => 0, 'comments' => 0, 'attachments' => 0, 'dependencies' => 0, 'skipped_attachments' => 0];

    public function handle(): int
    {
        $owner = User::query()->where('email', $this->argument('email'))->first();

        if (! $owner?->currentWorkspace) {
            $this->error('No WeberFlow account with a current workspace uses that email.');

            return self::FAILURE;
        }

        if ($this->option('from-backup')) {
            return $this->importBackupInventory($owner->currentWorkspace, $owner);
        }

        try {
            $this->asana = AsanaClient::fromConfig();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->owner = $owner;
        $this->workspace = $owner->currentWorkspace;
        $this->membersByEmail = $this->workspace->members()->get()->keyBy(fn (User $member): string => Str::lower($member->email));

        $this->info("Importing into the \"{$this->workspace->name}\" workspace as {$owner->name}.");

        foreach ($this->asanaProjects() as $asanaProject) {
            $this->importProject($asanaProject);
        }

        $this->linkDependencies();
        $this->report();

        return self::SUCCESS;
    }

    /**
     * Create the projects listed in an inventory backup's projects.json. Inventories hold no tasks, so a later
     * import through the API fills these same projects in, matched by their Asana id.
     */
    private function importBackupInventory(Workspace $workspace, User $owner): int
    {
        $path = rtrim((string) $this->option('from-backup'), '\\/').DIRECTORY_SEPARATOR.'projects.json';
        $projects = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        if (! is_array($projects)) {
            $this->error("No readable projects.json in {$this->option('from-backup')}.");

            return self::FAILURE;
        }

        $created = 0;
        $skipped = 0;

        foreach ($projects as $asanaProject) {
            $archived = (bool) ($asanaProject['archived'] ?? false);

            if (! isset($asanaProject['gid'], $asanaProject['name']) || ($archived && ! $this->option('archived'))
                || ($this->option('project') !== [] && ! in_array($asanaProject['gid'], $this->option('project'), true))) {
                $skipped++;

                continue;
            }

            $project = Project::query()->firstOrNew(['workspace_id' => $workspace->id, 'asana_gid' => (string) $asanaProject['gid']]);
            $project->name = Str::limit($asanaProject['name'] ?: 'Untitled project', 250, '');

            if (! $project->exists) {
                $project->fill(['owner_id' => $owner->id, 'status' => $archived ? 'complete' : 'on_track', 'privacy' => 'workspace']);
                $project->save();
                $project->sections()->create(['name' => 'General', 'position' => 0]);
                $created++;
            } else {
                $project->save();
            }
        }

        $this->info(sprintf('%d project(s) created, %d already there, %d skipped, in "%s".', $created, count($projects) - $created - $skipped, $skipped, $workspace->name));
        $this->line('The backup lists projects only. Set ASANA_ACCESS_TOKEN and run the import without --from-backup to bring in their tasks.');

        return self::SUCCESS;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function asanaProjects(): array
    {
        $projectFields = 'name,notes,archived,privacy_setting,start_on,due_on,created_at,current_status_update.status_type';

        // Named projects are fetched directly instead of listing every project in every workspace.
        if ($this->option('project') !== []) {
            return array_map(fn (string $gid): array => $this->asana->get("/projects/{$gid}", ['opt_fields' => $projectFields]), $this->option('project'));
        }

        $workspaceIds = $this->option('asana-workspace')
            ? [$this->option('asana-workspace')]
            : array_column($this->asana->all('/workspaces'), 'gid');
        $projects = [];

        foreach ($workspaceIds as $workspaceId) {
            $query = ['workspace' => $workspaceId, 'opt_fields' => $projectFields];

            if (! $this->option('archived')) {
                $query['archived'] = 'false';
            }

            array_push($projects, ...$this->asana->all('/projects', $query));
        }

        return $projects;
    }

    /**
     * @param  array<string, mixed>  $asanaProject
     */
    private function importProject(array $asanaProject): void
    {
        $project = Project::query()->firstOrNew(['workspace_id' => $this->workspace->id, 'asana_gid' => $asanaProject['gid']]);
        $project->fill([
            'owner_id' => $project->owner_id ?? $this->owner->id,
            'name' => Str::limit($asanaProject['name'] ?: 'Untitled project', 250, ''),
            'description' => $asanaProject['notes'] ?: null,
            'status' => $this->projectStatus($asanaProject),
            'privacy' => ($asanaProject['privacy_setting'] ?? 'public_to_workspace') === 'public_to_workspace' ? 'workspace' : 'private',
            'start_date' => $asanaProject['start_on'] ?? null,
            'due_date' => $asanaProject['due_on'] ?? null,
        ]);
        $this->keepCreatedAt($project, $asanaProject['created_at'] ?? null);
        $project->save();
        $this->totals['projects']++;

        $sectionIds = [];

        foreach ($this->asana->all("/projects/{$asanaProject['gid']}/sections", ['opt_fields' => 'name']) as $position => $asanaSection) {
            $section = ProjectSection::query()->updateOrCreate(
                ['project_id' => $project->id, 'asana_gid' => $asanaSection['gid']],
                ['name' => Str::limit($asanaSection['name'] ?: 'Untitled section', 250, ''), 'position' => $position],
            );
            $sectionIds[$asanaSection['gid']] = $section->id;
            $this->totals['sections']++;
        }

        $tasks = $this->asana->all('/tasks', ['project' => $asanaProject['gid'], 'opt_fields' => self::TASK_FIELDS]);

        foreach ($tasks as $position => $asanaTask) {
            $asanaSection = collect($asanaTask['memberships'] ?? [])->firstWhere('project.gid', $asanaProject['gid'])['section'] ?? null;
            $sectionGid = $asanaSection['gid'] ?? null;

            // Asana sometimes lists no sections for a project whose tasks still sit in them: create those from the task.
            if ($sectionGid !== null && ! isset($sectionIds[$sectionGid])) {
                $sectionIds[$sectionGid] = ProjectSection::query()->firstOrCreate(
                    ['project_id' => $project->id, 'asana_gid' => $sectionGid],
                    ['name' => Str::limit(($asanaSection['name'] ?? '') ?: 'Untitled section', 250, ''), 'position' => (int) $project->sections()->max('position') + 1],
                )->id;
                $this->totals['sections']++;
            }

            $this->importTask($asanaTask, $project, $sectionIds[$sectionGid] ?? null, null, $position);
        }

        $this->line(sprintf('  %s: %d task(s)', $project->name, count($tasks)));
    }

    /**
     * @param  array<string, mixed>  $asanaTask
     */
    private function importTask(array $asanaTask, Project $project, ?int $sectionId, ?int $parentId, int $position): void
    {
        $assignee = $this->person($asanaTask['assignee'] ?? null);
        $completed = (bool) ($asanaTask['completed'] ?? false);
        $subtype = $asanaTask['resource_subtype'] ?? 'default_task';

        $task = Task::query()->firstOrNew(['project_id' => $project->id, 'asana_gid' => $asanaTask['gid']]);
        $task->fill([
            'workspace_id' => $this->workspace->id,
            'section_id' => $sectionId,
            'creator_id' => $task->creator_id ?? $this->owner->id,
            'assignee_id' => $assignee?->id,
            'parent_id' => $parentId,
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
        $this->keepCreatedAt($task, $asanaTask['created_at'] ?? null);
        $task->save();
        $this->totals['tasks']++;

        $this->taskIds[$asanaTask['gid']][] = $task->id;
        $this->pendingDependencies[$task->id] = array_column($asanaTask['dependencies'] ?? [], 'gid');

        if (! $this->option('skip-comments')) {
            $this->importComments($asanaTask['gid'], $task);
        }

        if (! $this->option('skip-attachments')) {
            $this->importAttachments($asanaTask['gid'], $task);
        }

        if (($asanaTask['num_subtasks'] ?? 0) > 0) {
            foreach ($this->asana->all("/tasks/{$asanaTask['gid']}/subtasks", ['opt_fields' => self::TASK_FIELDS]) as $subPosition => $subtask) {
                $this->importTask($subtask, $project, $sectionId, $task->id, $subPosition);
            }
        }
    }

    private function importComments(string $asanaTaskId, Task $task): void
    {
        $stories = $this->asana->all("/tasks/{$asanaTaskId}/stories", ['opt_fields' => 'resource_subtype,text,created_at,created_by.email,created_by.name']);

        foreach ($stories as $story) {
            if (($story['resource_subtype'] ?? null) !== 'comment_added' || blank($story['text'] ?? null)) {
                continue;
            }

            $author = $this->person($story['created_by'] ?? null);
            $body = $author ? $story['text'] : sprintf('%s (from Asana): %s', $story['created_by']['name'] ?? 'Someone', $story['text']);

            $comment = Comment::query()->firstOrNew(['task_id' => $task->id, 'asana_gid' => $story['gid']]);
            $comment->fill(['workspace_id' => $task->workspace_id, 'author_id' => $author?->id ?? $this->owner->id, 'body' => $body]);
            $this->keepCreatedAt($comment, $story['created_at'] ?? null);
            $comment->save();
            $this->totals['comments']++;
        }
    }

    private function importAttachments(string $asanaTaskId, Task $task): void
    {
        $attachments = $this->asana->all('/attachments', ['parent' => $asanaTaskId, 'opt_fields' => 'name,download_url,host,created_at']);
        $disk = config('filesystems.attachments', 'local');

        foreach ($attachments as $asanaAttachment) {
            if (Attachment::query()->where('task_id', $task->id)->where('asana_gid', $asanaAttachment['gid'])->exists()) {
                continue;
            }

            if (blank($asanaAttachment['download_url'] ?? null)) {
                $this->totals['skipped_attachments']++;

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
            $this->totals['attachments']++;
        }
    }

    private function linkDependencies(): void
    {
        foreach ($this->pendingDependencies as $taskId => $predecessorGids) {
            $predecessorIds = collect($predecessorGids)
                ->flatMap(fn (string $gid): array => $this->taskIds[$gid] ?? [])
                ->reject(fn (int $id): bool => $id === $taskId)
                ->unique()
                ->values()
                ->all();

            if ($predecessorIds !== []) {
                $this->totals['dependencies'] += count(Task::query()->find($taskId)->predecessors()->syncWithoutDetaching($predecessorIds)['attached']);
            }
        }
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
        }

        return $member;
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
        $status = $asanaProject['current_status_update']['status_type'] ?? null;

        return match ($status) {
            'at_risk' => 'at_risk',
            'off_track' => 'off_track',
            'complete' => 'complete',
            default => $asanaProject['archived'] ?? false ? 'complete' : 'on_track',
        };
    }

    private function keepCreatedAt(Model $model, ?string $createdAt): void
    {
        if ($createdAt && ! $model->exists) {
            $model->created_at = Carbon::parse($createdAt);
        }
    }

    private function report(): void
    {
        $this->newLine();
        $this->table(['Imported', 'Count'], collect($this->totals)->map(fn (int $count, string $label): array => [Str::headline($label), $count])->values()->all());

        if ($this->unmatchedPeople !== []) {
            $this->warn('These Asana people have no WeberFlow account in this workspace, so their tasks are unassigned and their comments are posted under your name with their name in front:');

            foreach ($this->unmatchedPeople as $name => $email) {
                $this->line("  - {$name} <{$email}>");
            }

            $this->line('Add them on the People page and run the import again to assign their work to them.');
        }
    }
}
