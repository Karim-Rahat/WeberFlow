<?php

namespace App\Console\Commands;

use App\Models\AsanaSync;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AsanaClient;
use App\Services\AsanaImporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use RuntimeException;

#[Signature('asana:import
    {email : Email of the WeberFlow account that owns the import; its current workspace receives the projects}
    {--project=* : Only import these Asana project ids}
    {--skip=* : Leave out these Asana project ids}
    {--asana-workspace= : Only import from this Asana workspace id}
    {--archived : Include archived Asana projects}
    {--skip-comments : Do not import task comments}
    {--skip-attachments : Do not download task attachments}
    {--dry-run : Only report what an import would add or change}
    {--teams-only : Only bring over Asana teams, their members and who each project is shared with}
    {--restart : Start over instead of continuing an import that stopped part-way}
    {--from-backup= : Folder of an Asana inventory backup; creates its listed projects without calling Asana}')]
#[Description('Copy projects, sections, tasks, subtasks, comments, attachments and dependencies from Asana')]
class ImportFromAsana extends Command
{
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
            $importer = new AsanaImporter(AsanaClient::fromConfig());
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $workspace = $owner->currentWorkspace;

        // A teams-only pass touches no projects or tasks, so it may run beside a check or an import.
        if (! $this->option('teams-only') && AsanaSync::query()->where('workspace_id', $workspace->id)->whereIn('status', AsanaSync::UNFINISHED)->exists()) {
            $this->error('An Asana import or check is already running for this workspace. Stop it in Settings first.');

            return self::FAILURE;
        }

        $sync = $this->sync($workspace, $owner);
        $this->info(sprintf(
            '%s "%s" as %s%s.',
            $sync->dry_run ? 'Checking Asana against' : 'Importing into',
            $workspace->name,
            $owner->name,
            $sync->project_index > 0 ? sprintf(', continuing from project %d of %d', $sync->project_index + 1, count($sync->projects ?? [])) : '',
        ));

        // Held for the whole run so Settings shows it as working, and so a Stop there waits for it.
        $lock = $sync->lock(86400);
        $lock->get();

        try {
            if ($this->option('teams-only')) {
                $importer->importTeams($sync);

                foreach ($sync->refresh()->summary['teams'] ?? [] as $team) {
                    $this->line(sprintf('  %s (%s): %s', $team['name'], $team['status'], $team['members_added'] === [] ? 'members already match' : 'added '.implode(', ', $team['members_added'])));
                }

                $sharing = $sync->summary['sharing'] ?? ['shares_new' => 0, 'shares_changed' => 0];
                $this->line(sprintf('  Project sharing: %d added, %d changed', $sharing['shares_new'], $sharing['shares_changed']));

                return self::SUCCESS;
            }

            $importer->advance($sync, null, fn (array $stats) => $this->line($this->projectLine($stats)));
        } finally {
            $lock->release();
        }

        $this->report($sync->refresh());

        return self::SUCCESS;
    }

    /**
     * Carry on with an import that stopped part-way, or start a new run.
     */
    private function sync(Workspace $workspace, User $owner): AsanaSync
    {
        $options = [
            'archived' => (bool) $this->option('archived'),
            'only' => $this->option('project'),
            'skip' => $this->option('skip'),
            'asana_workspace' => $this->option('asana-workspace'),
            'teams_only' => (bool) $this->option('teams-only'),
            'comments' => ! $this->option('skip-comments'),
            'attachments' => ! $this->option('skip-attachments'),
        ];
        $latest = AsanaSync::query()->where('workspace_id', $workspace->id)->where('dry_run', false)->latest('id')->first();

        if (! $this->option('dry-run') && ! $this->option('restart') && ! $this->option('teams-only') && in_array($latest?->status, ['cancelled', 'failed'], true)) {
            $latest->forceFill(['options' => [...$options, 'skip' => [...($latest->options['skip'] ?? []), ...$options['skip']]], 'error' => null, 'finished_at' => null])->save();

            return $latest;
        }

        return AsanaSync::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $owner->id,
            'dry_run' => (bool) $this->option('dry-run'),
            'status' => 'queued',
            'options' => $options,
        ]);
    }

    /**
     * @param  array<string, mixed>  $stats
     */
    private function projectLine(array $stats): string
    {
        if ($stats['skipped']) {
            return "  {$stats['name']}: skipped";
        }

        $verb = $this->option('dry-run') ? 'to add' : 'added';

        return sprintf(
            '  %s: %d task(s) %s, %d changed, %d unchanged, %d comment(s) and %d file(s) %s%s',
            $stats['name'],
            $stats['tasks_new'],
            $verb,
            $stats['tasks_changed'],
            $stats['tasks_unchanged'],
            $stats['comments_new'],
            $stats['attachments_new'],
            $verb,
            $stats['project'] === 'new' ? ' (new project)' : '',
        );
    }

    private function report(AsanaSync $sync): void
    {
        $results = collect($sync->results ?? [])->reject(fn (array $stats): bool => $stats['skipped']);
        $this->newLine();
        $this->table([$sync->dry_run ? 'Not yet in WeberFlow' : 'Imported', 'Count'], [
            ['New projects', $results->where('project', 'new')->count()],
            ['New sections', $results->sum('sections_new')],
            ['New tasks', $results->sum('tasks_new')],
            ['Changed tasks', $results->sum('tasks_changed')],
            ['Unchanged tasks', $results->sum('tasks_unchanged')],
            ['New comments', $results->sum('comments_new')],
            ['New attachments', $results->sum('attachments_new')],
            ['Attachments Asana cannot download', $results->sum('attachments_unavailable')],
            ['Dependencies linked', $results->sum('dependencies_new')],
        ]);

        if ($sync->unmatched_people) {
            $this->warn('These Asana people have no WeberFlow account in this workspace, so their tasks are unassigned and their comments are posted under your name with their name in front:');

            foreach ($sync->unmatched_people as $name => $email) {
                $this->line("  - {$name} <{$email}>");
            }

            $this->line('Add them on the People page and run the import again to assign their work to them.');
        }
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
}
