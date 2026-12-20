<?php

namespace Tests\Feature;

use App\Actions\CreateUserWithWorkspace;
use App\Jobs\ContinueAsanaSync;
use App\Models\AsanaSync;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AsanaImportTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.asana.token' => 'test-token']);
        Storage::fake('local');
    }

    public function test_it_copies_projects_with_their_tasks_comments_attachments_and_dependencies(): void
    {
        $owner = $this->createUserWithWorkspace();
        $teammate = User::factory()->create(['email' => 'teammate@example.com']);
        $owner->currentWorkspace->members()->attach($teammate->id, ['role' => 'member', 'status' => 'active', 'joined_at' => now()]);
        $this->fakeAsana();

        $this->artisan('asana:import', ['email' => $owner->email])
            ->expectsOutputToContain('Outside Person')
            ->assertSuccessful();

        $project = Project::query()->where('asana_gid', 'P1')->sole();
        $this->assertSame('Bug Tracking', $project->name);
        $this->assertSame('private', $project->privacy);
        $this->assertSame('at_risk', $project->status);
        $this->assertSame(['To do', 'Done'], $project->sections()->pluck('name')->all());

        $checkout = Task::query()->where('asana_gid', 'T1')->sole();
        $this->assertSame($teammate->id, $checkout->assignee_id);
        $this->assertSame('high', $checkout->priority);
        $this->assertSame('To do', $checkout->section->name);
        $this->assertSame('2026-11-02', $checkout->created_at->toDateString());
        $this->assertSame($teammate->id, $checkout->creator_id);
        $this->assertSame([['Urgent', 'dark-red', 'TG1']], $checkout->tags->map(fn ($tag): array => [$tag->name, $tag->color, $tag->asana_gid])->all());

        $upload = Task::query()->where('asana_gid', 'T2')->sole();
        $this->assertSame($owner->id, $upload->creator_id);
        $this->assertSame('complete', $upload->status);
        $this->assertNull($upload->assignee_id);
        $this->assertStringContainsString('Assigned in Asana to Outside Person', $upload->description);
        $this->assertSame([$checkout->id], $upload->predecessors()->pluck('tasks.id')->all());

        $subtask = Task::query()->where('asana_gid', 'S1')->sole();
        $this->assertSame($checkout->id, $subtask->parent_id);

        $comment = Comment::query()->where('asana_gid', 'C1')->sole();
        $this->assertSame($teammate->id, $comment->author_id);
        $this->assertSame('Reproduced on staging.', $comment->body);

        $attachment = Attachment::query()->where('asana_gid', 'A1')->sole();
        $this->assertSame('screenshot.png', $attachment->name);
        Storage::disk('local')->assertExists($attachment->path);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'files.example.com') && $request->hasHeader('Authorization'));
    }

    public function test_running_the_import_again_updates_instead_of_duplicating(): void
    {
        $owner = $this->createUserWithWorkspace();
        $this->fakeAsana();

        $this->artisan('asana:import', ['email' => $owner->email])->assertSuccessful();
        $this->artisan('asana:import', ['email' => $owner->email])->assertSuccessful();

        $this->assertSame(1, Project::query()->where('asana_gid', 'P1')->count());
        $this->assertSame(3, Task::query()->whereNotNull('asana_gid')->count());
        $this->assertSame(1, Comment::query()->whereNotNull('asana_gid')->count());
        $this->assertSame(1, Attachment::query()->whereNotNull('asana_gid')->count());
        $this->assertSame(1, Tag::query()->count());
        $this->assertSame(1, Task::query()->where('asana_gid', 'T1')->sole()->tags()->count());
    }

    public function test_named_projects_are_fetched_directly_without_listing_workspaces(): void
    {
        $owner = $this->createUserWithWorkspace();
        $this->fakeAsana();

        $this->artisan('asana:import', ['email' => $owner->email, '--project' => ['P1']])->assertSuccessful();

        $project = Project::query()->where('asana_gid', 'P1')->sole();
        $this->assertSame(['To do', 'Done'], $project->sections()->orderBy('position')->pluck('name')->all());
        $this->assertSame(2, $project->tasks()->whereNull('parent_id')->whereNotNull('section_id')->count());
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/workspaces'));
    }

    public function test_skipped_projects_are_left_out(): void
    {
        $owner = $this->createUserWithWorkspace();
        $this->fakeAsana();

        $this->artisan('asana:import', ['email' => $owner->email, '--skip' => ['P1']])
            ->expectsOutputToContain('Bug Tracking: skipped')
            ->assertSuccessful();

        $this->assertFalse(Project::query()->where('asana_gid', 'P1')->exists());
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/tasks'));
    }

    public function test_dry_run_reports_what_is_missing_without_writing_anything(): void
    {
        $owner = $this->createUserWithWorkspace();
        $this->fakeAsana();

        $this->artisan('asana:import', ['email' => $owner->email, '--dry-run' => true])
            ->expectsOutputToContain('Bug Tracking: 3 task(s) to add')
            ->assertSuccessful();

        $this->assertFalse(Project::query()->where('asana_gid', 'P1')->exists());
        $this->assertSame(0, Task::query()->count());
        Storage::disk('local')->assertDirectoryEmpty('/');
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'files.example.com'));

        $results = AsanaSync::query()->sole()->results['P1'];
        $this->assertSame(['new', 3, 1, 1], [$results['project'], $results['tasks_new'], $results['comments_new'], $results['attachments_new']]);
        $this->assertContains('Image upload fails', $results['new_tasks']);
    }

    public function test_reimport_leaves_matching_records_alone_and_only_adds_what_is_new(): void
    {
        $owner = $this->createUserWithWorkspace();
        $this->fakeAsana();
        $this->artisan('asana:import', ['email' => $owner->email])->assertSuccessful();

        $comment = Comment::query()->where('asana_gid', 'C1')->sole();
        $comment->update(['body' => 'Edited in WeberFlow']);
        $task = Task::query()->where('asana_gid', 'T1')->sole();
        $this->travel(5)->minutes();

        $this->artisan('asana:import', ['email' => $owner->email, '--dry-run' => true])->assertSuccessful();
        $check = AsanaSync::query()->where('dry_run', true)->sole()->results['P1'];
        $this->assertSame([0, 0, 3, 0, 0], [$check['tasks_new'], $check['tasks_changed'], $check['tasks_unchanged'], $check['comments_new'], $check['attachments_new']]);

        $this->artisan('asana:import', ['email' => $owner->email])->assertSuccessful();

        $this->assertSame('Edited in WeberFlow', $comment->fresh()->body);
        $this->assertTrue($task->updated_at->eq($task->fresh()->updated_at));
    }

    public function test_a_stopped_import_continues_from_the_task_it_reached(): void
    {
        $owner = $this->createUserWithWorkspace();
        $this->fakeAsana();
        AsanaSync::factory()->stoppedHalfway()->create(['workspace_id' => $owner->current_workspace_id, 'user_id' => $owner->id]);

        $this->artisan('asana:import', ['email' => $owner->email])
            ->expectsOutputToContain('continuing from project 2 of 2')
            ->assertSuccessful();

        $this->assertSame(1, AsanaSync::query()->count());
        $this->assertSame('completed', AsanaSync::query()->sole()->status);
        $this->assertFalse(Task::query()->where('asana_gid', 'T1')->exists());
        $this->assertTrue(Task::query()->where('asana_gid', 'T2')->exists());
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'P0'));
    }

    public function test_admins_run_and_stop_imports_from_settings(): void
    {
        Queue::fake();
        $owner = $this->createUserWithWorkspace();
        $workspaceId = $owner->current_workspace_id;

        $this->actingAs($owner)->postJson("/api/v1/workspaces/{$workspaceId}/asana-sync", ['dry_run' => true])
            ->assertAccepted()
            ->assertJsonPath('data.check.status', 'queued')
            ->assertJsonPath('data.connected', true);
        Queue::assertPushed(ContinueAsanaSync::class);

        $this->actingAs($owner)->postJson("/api/v1/workspaces/{$workspaceId}/asana-sync", ['dry_run' => false])->assertStatus(409);

        $sync = AsanaSync::query()->sole();
        $this->actingAs($owner)->postJson("/api/v1/workspaces/{$workspaceId}/asana-sync/{$sync->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.check.status', 'cancelled');

        $this->actingAs($owner)->putJson("/api/v1/workspaces/{$workspaceId}/asana-sync/skipped-projects", ['project_gids' => ['1204319653604722']])
            ->assertOk()
            ->assertJsonPath('data.skipped_projects', ['1204319653604722']);
    }

    public function test_the_queued_job_imports_and_resumes_a_stopped_import(): void
    {
        Queue::fake();
        $owner = $this->createUserWithWorkspace();
        $this->fakeAsana();
        $stopped = AsanaSync::factory()->stoppedHalfway()->create(['workspace_id' => $owner->current_workspace_id, 'user_id' => $owner->id]);

        $this->actingAs($owner)->getJson("/api/v1/workspaces/{$owner->current_workspace_id}/asana-sync")->assertJsonPath('data.can_resume', true);
        $this->actingAs($owner)->postJson("/api/v1/workspaces/{$owner->current_workspace_id}/asana-sync", ['dry_run' => false])
            ->assertAccepted()
            ->assertJsonPath('data.import.id', $stopped->id);

        (new ContinueAsanaSync($stopped->id))->handle();

        $this->assertSame('completed', $stopped->fresh()->status);
        $this->assertSame(100.0, $stopped->fresh()->percent());
        $this->assertTrue(Task::query()->where('asana_gid', 'T2')->exists());
    }

    public function test_members_cannot_use_the_asana_import(): void
    {
        $owner = $this->createUserWithWorkspace();
        $member = User::factory()->create();
        $owner->currentWorkspace->members()->attach($member->id, ['role' => 'member', 'status' => 'active', 'joined_at' => now()]);

        $this->actingAs($member)->getJson("/api/v1/workspaces/{$owner->current_workspace_id}/asana-sync")->assertForbidden();
        $this->actingAs($member)->postJson("/api/v1/workspaces/{$owner->current_workspace_id}/asana-sync", ['dry_run' => true])->assertForbidden();
    }

    public function test_teams_come_over_with_members_and_photos_matching_other_email_addresses(): void
    {
        Storage::fake('public');
        $owner = $this->createUserWithWorkspace();
        $teammate = User::factory()->create(['name' => 'Teammate', 'email' => 'teammate@company.example']);
        $owner->currentWorkspace->members()->attach($teammate->id, ['role' => 'member', 'status' => 'active', 'joined_at' => now()]);
        $owner->currentWorkspace->forceFill(['settings' => ['asana_email_aliases' => ['teammate@example.com' => 'teammate@company.example']]])->save();
        $this->fakeAsana();

        $this->artisan('asana:import', ['email' => $owner->email])->assertSuccessful();

        $team = Team::query()->where('asana_gid', 'TM1')->sole();
        $this->assertSame(['Platform', 'Hey, we are the platform team!'], [$team->name, $team->description]);
        $this->assertSame(['Teammate' => 'lead'], $team->members()->get()->mapWithKeys(fn (User $member): array => [$member->name => $member->pivot->role])->all());
        $this->assertSame($team->id, Project::query()->where('asana_gid', 'P1')->value('team_id'));
        $this->assertSame($teammate->id, Task::query()->where('asana_gid', 'T1')->value('assignee_id'));
        Storage::disk('public')->assertExists($teammate->fresh()->avatar_path);
        $this->assertArrayHasKey('Studio Contact', AsanaSync::query()->sole()->unmatched_people);

        $project = Project::query()->where('asana_gid', 'P1')->sole();
        $this->assertSame([$team->id => 'viewer'], $project->teams()->pluck('project_teams.role', 'teams.id')->all());
        $this->assertSame([$teammate->id => 'commenter'], $project->members()->pluck('project_members.role', 'users.id')->all());
        $this->assertSame(2, AsanaSync::query()->sole()->results['P1']['shares_new']);
    }

    public function test_sharing_already_matching_asana_is_left_alone_and_weberflow_additions_are_kept(): void
    {
        $owner = $this->createUserWithWorkspace();
        $teammate = User::factory()->create(['email' => 'teammate@example.com']);
        $colleague = User::factory()->create();
        foreach ([$teammate, $colleague] as $person) {
            $owner->currentWorkspace->members()->attach($person->id, ['role' => 'member', 'status' => 'active', 'joined_at' => now()]);
        }
        $this->fakeAsana();
        $this->artisan('asana:import', ['email' => $owner->email])->assertSuccessful();
        $project = Project::query()->where('asana_gid', 'P1')->sole();
        $project->members()->attach($colleague->id, ['role' => 'editor']);
        $project->members()->updateExistingPivot($teammate->id, ['role' => 'viewer']);

        $this->artisan('asana:import', ['email' => $owner->email, '--teams-only' => true])
            ->expectsOutputToContain('Project sharing: 0 added, 1 changed')
            ->assertSuccessful();

        $this->assertSame([$teammate->id => 'commenter', $colleague->id => 'editor'], $project->members()->orderBy('users.id')->pluck('project_members.role', 'users.id')->all());
    }

    public function test_sections_missing_from_the_project_list_are_created_from_the_tasks(): void
    {
        $owner = $this->createUserWithWorkspace();
        Http::fake(['app.asana.com/api/1.0/projects/P1/sections*' => Http::response(['data' => []])]);
        $this->fakeAsana();

        $this->artisan('asana:import', ['email' => $owner->email])->assertSuccessful();

        $project = Project::query()->where('asana_gid', 'P1')->sole();
        $this->assertSame(['To do'], $project->sections()->pluck('name')->all());
        $this->assertSame(2, $project->tasks()->whereNull('parent_id')->whereNotNull('section_id')->count());
    }

    public function test_inventory_backup_creates_listed_projects_that_a_later_import_fills_in(): void
    {
        config(['services.asana.token' => null]);
        $owner = $this->createUserWithWorkspace();
        $backup = storage_path('framework/testing/asana-backup');
        @mkdir($backup, 0777, true);
        file_put_contents($backup.'/projects.json', json_encode([
            ['gid' => 'P1', 'name' => 'Bug Tracking', 'archived' => false],
            ['gid' => 'P9', 'name' => 'Old client site', 'archived' => true],
        ]));
        $this->fakeAsana();

        $this->artisan('asana:import', ['email' => $owner->email, '--from-backup' => $backup])->assertSuccessful();
        $this->assertSame(['P1'], Project::query()->pluck('asana_gid')->all());

        $this->artisan('asana:import', ['email' => $owner->email, '--from-backup' => $backup, '--archived' => true])->assertSuccessful();
        $this->assertSame('complete', Project::query()->where('asana_gid', 'P9')->sole()->status);
        Http::assertNothingSent();

        config(['services.asana.token' => 'test-token']);
        $this->artisan('asana:import', ['email' => $owner->email])->assertSuccessful();

        $this->assertSame(1, Project::query()->where('asana_gid', 'P1')->count());
        $this->assertSame(2, Project::query()->where('asana_gid', 'P1')->sole()->tasks()->whereNull('parent_id')->count());
        unlink($backup.'/projects.json');
    }

    public function test_it_explains_how_to_add_a_token_when_none_is_set(): void
    {
        config(['services.asana.token' => null]);
        $owner = $this->createUserWithWorkspace();
        Http::fake();

        $this->artisan('asana:import', ['email' => $owner->email])
            ->expectsOutputToContain('ASANA_ACCESS_TOKEN')
            ->assertFailed();

        Http::assertNothingSent();
    }

    private function fakeAsana(): void
    {
        $api = 'app.asana.com/api/1.0';
        $task = fn (string $gid, string $name, array $overrides = []): array => [
            'gid' => $gid, 'name' => $name, 'notes' => '', 'completed' => false, 'completed_at' => null, 'created_at' => '2026-11-02T09:00:00.000Z',
            'due_on' => null, 'start_on' => null, 'resource_subtype' => 'default_task', 'num_subtasks' => 0, 'assignee' => null,
            'memberships' => [['project' => ['gid' => 'P1'], 'section' => ['gid' => 'SEC1', 'name' => 'To do']]], 'dependencies' => [], 'custom_fields' => [],
            ...$overrides,
        ];

        Http::fake([
            "{$api}/workspaces*" => Http::response(['data' => [['gid' => 'W1', 'name' => 'Company']]]),
            "{$api}/projects/P1/sections*" => Http::response(['data' => [['gid' => 'SEC1', 'name' => 'To do'], ['gid' => 'SEC2', 'name' => 'Done']]]),
            "{$api}/projects/P1?*" => Http::response(['data' => [
                'gid' => 'P1', 'name' => 'Bug Tracking', 'notes' => 'Portal bugs', 'archived' => false, 'privacy_setting' => 'private',
                'start_on' => null, 'due_on' => '2026-12-31', 'created_at' => '2026-10-01T00:00:00.000Z', 'current_status_update' => ['status_type' => 'at_risk'], 'team' => ['gid' => 'TM1', 'name' => 'Platform'],
            ]]),
            "{$api}/projects*" => Http::response(['data' => [[
                'gid' => 'P1', 'name' => 'Bug Tracking', 'notes' => 'Portal bugs', 'archived' => false, 'privacy_setting' => 'private',
                'start_on' => null, 'due_on' => '2026-12-31', 'created_at' => '2026-10-01T00:00:00.000Z', 'current_status_update' => ['status_type' => 'at_risk'], 'team' => ['gid' => 'TM1', 'name' => 'Platform'],
            ]], 'next_page' => null]),
            "{$api}/teams/TM1*" => Http::response(['data' => ['gid' => 'TM1', 'description' => 'Hey, we are the platform team!']]),
            "{$api}/memberships*" => Http::response(['data' => [
                ['access_level' => 'viewer', 'member' => ['gid' => 'TM1', 'name' => 'Platform', 'resource_type' => 'team']],
                ['access_level' => 'commenter', 'member' => ['gid' => 'U1', 'name' => 'Teammate', 'email' => 'teammate@example.com', 'resource_type' => 'user']],
                ['access_level' => 'admin', 'member' => ['gid' => 'U2', 'name' => 'Outside Person', 'email' => 'outside@example.com', 'resource_type' => 'user']],
            ]]),
            "{$api}/team_memberships*" => Http::response(['data' => [
                ['is_admin' => true, 'user' => ['gid' => 'U1', 'name' => 'Teammate', 'email' => 'teammate@example.com', 'photo' => ['image_128x128' => 'https://files.example.com/u1.png']]],
                ['is_admin' => false, 'user' => ['gid' => 'U3', 'name' => 'Studio Contact', 'email' => 'contact@studio.example']],
            ]]),
            "{$api}/tasks/T1/subtasks*" => Http::response(['data' => [$task('S1', 'Write a failing test', ['memberships' => []])]]),
            "{$api}/tasks/T1/stories*" => Http::response(['data' => [
                ['gid' => 'C0', 'resource_subtype' => 'assigned', 'text' => 'assigned to Teammate', 'created_at' => '2026-11-02T10:00:00.000Z', 'created_by' => null],
                ['gid' => 'C1', 'resource_subtype' => 'comment_added', 'text' => 'Reproduced on staging.', 'created_at' => '2026-11-03T10:00:00.000Z', 'created_by' => ['gid' => 'U1', 'name' => 'Teammate', 'email' => 'teammate@example.com']],
            ]]),
            "{$api}/tasks/*/stories*" => Http::response(['data' => []]),
            "{$api}/attachments*parent=T1*" => Http::response(['data' => [
                ['gid' => 'A1', 'name' => 'screenshot.png', 'download_url' => 'https://files.example.com/a1.png', 'host' => 'asana', 'created_at' => '2026-11-03T11:00:00.000Z'],
                ['gid' => 'A2', 'name' => 'Spec', 'download_url' => null, 'host' => 'gdrive', 'created_at' => '2026-11-03T11:00:00.000Z'],
            ]]),
            "{$api}/attachments*" => Http::response(['data' => []]),
            "{$api}/tasks*" => Http::response(['data' => [
                $task('T1', 'Checkout button disabled after going back', [
                    'num_subtasks' => 1,
                    'assignee' => ['gid' => 'U1', 'name' => 'Teammate', 'email' => 'teammate@example.com'],
                    'created_by' => ['gid' => 'U1', 'name' => 'Teammate', 'email' => 'teammate@example.com'],
                    'tags' => [['gid' => 'TG1', 'name' => 'Urgent', 'color' => 'dark-red']],
                    'custom_fields' => [['name' => 'Priority', 'display_value' => 'High']],
                ]),
                $task('T2', 'Image upload fails', [
                    'completed' => true, 'completed_at' => '2026-11-05T12:00:00.000Z',
                    'assignee' => ['gid' => 'U2', 'name' => 'Outside Person', 'email' => 'outside@example.com'],
                    'dependencies' => [['gid' => 'T1']],
                ]),
            ], 'next_page' => null]),
            'files.example.com/u1.png' => Http::response(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=')),
            'files.example.com/*' => Http::response('fake-png-bytes'),
        ]);
    }

    private function createUserWithWorkspace(): User
    {
        return app(CreateUserWithWorkspace::class)->handle(['name' => 'Import Owner', 'email' => 'owner@example.com', 'password' => 'password', 'workspace_name' => 'Imported', 'timezone' => 'UTC']);
    }
}
