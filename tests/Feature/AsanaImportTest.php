<?php

namespace Tests\Feature;

use App\Actions\CreateUserWithWorkspace;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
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

        $upload = Task::query()->where('asana_gid', 'T2')->sole();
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
                'start_on' => null, 'due_on' => '2026-12-31', 'created_at' => '2026-10-01T00:00:00.000Z', 'current_status_update' => ['status_type' => 'at_risk'],
            ]]),
            "{$api}/projects*" => Http::response(['data' => [[
                'gid' => 'P1', 'name' => 'Bug Tracking', 'notes' => 'Portal bugs', 'archived' => false, 'privacy_setting' => 'private',
                'start_on' => null, 'due_on' => '2026-12-31', 'created_at' => '2026-10-01T00:00:00.000Z', 'current_status_update' => ['status_type' => 'at_risk'],
            ]], 'next_page' => null]),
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
                    'custom_fields' => [['name' => 'Priority', 'display_value' => 'High']],
                ]),
                $task('T2', 'Image upload fails', [
                    'completed' => true, 'completed_at' => '2026-11-05T12:00:00.000Z',
                    'assignee' => ['gid' => 'U2', 'name' => 'Outside Person', 'email' => 'outside@example.com'],
                    'dependencies' => [['gid' => 'T1']],
                ]),
            ], 'next_page' => null]),
            'files.example.com/*' => Http::response('fake-png-bytes'),
        ]);
    }

    private function createUserWithWorkspace(): User
    {
        return app(CreateUserWithWorkspace::class)->handle(['name' => 'Import Owner', 'email' => 'owner@example.com', 'password' => 'password', 'workspace_name' => 'Imported', 'timezone' => 'UTC']);
    }
}
