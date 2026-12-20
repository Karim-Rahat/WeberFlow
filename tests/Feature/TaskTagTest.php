<?php

namespace Tests\Feature;

use App\Actions\CreateUserWithWorkspace;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class TaskTagTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_tagging_a_task_creates_the_tag_once_and_shows_it_with_the_creator_in_the_project(): void
    {
        $owner = $this->createUserWithWorkspace();
        $project = $this->createProject($owner);
        $task = $this->createTask($project, $owner);
        $other = $this->createTask($project, $owner);

        $this->actingAs($owner)->postJson("/api/v1/tasks/{$task->id}/tags", ['name' => '  Urgent '])
            ->assertCreated()->assertJsonPath('data.0.name', 'Urgent');
        $this->actingAs($owner)->postJson("/api/v1/tasks/{$other->id}/tags", ['name' => 'Urgent'])->assertCreated();
        $this->actingAs($owner)->postJson("/api/v1/tasks/{$task->id}/tags", ['name' => 'Urgent'])->assertCreated()->assertJsonCount(1, 'data');

        $this->assertSame(1, Tag::query()->count());

        $tasks = collect($this->actingAs($owner)->getJson("/api/v1/projects/{$project->id}")->assertOk()->json('data.tasks'))->keyBy('id');
        $this->assertSame('Urgent', $tasks[$task->id]['tags'][0]['name']);
        $this->assertSame($owner->name, $tasks[$task->id]['creator']['name']);
        $this->assertNotNull($tasks[$task->id]['created_at']);

        $this->actingAs($owner)->getJson("/api/v1/workspaces/{$owner->current_workspace_id}/tags")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Urgent');
    }

    public function test_removing_a_tag_keeps_it_for_other_tasks(): void
    {
        $owner = $this->createUserWithWorkspace();
        $project = $this->createProject($owner);
        $task = $this->createTask($project, $owner);
        $other = $this->createTask($project, $owner);
        $tag = Tag::factory()->create(['workspace_id' => $owner->current_workspace_id, 'name' => 'Backend']);
        $task->tags()->attach($tag->id);
        $other->tags()->attach($tag->id);

        $this->actingAs($owner)->deleteJson("/api/v1/tasks/{$task->id}/tags/{$tag->id}")->assertOk()->assertJsonCount(0, 'data');

        $this->assertSame(0, $task->tags()->count());
        $this->assertSame(1, $other->tags()->count());
    }

    public function test_a_viewer_cannot_tag_tasks(): void
    {
        $owner = $this->createUserWithWorkspace();
        $viewer = $this->addMember($owner);
        $project = $this->createProject($owner, ['privacy' => 'private']);
        $project->members()->attach($viewer->id, ['role' => 'viewer']);
        $task = $this->createTask($project, $owner);

        $this->actingAs($viewer)->postJson("/api/v1/tasks/{$task->id}/tags", ['name' => 'Urgent'])->assertForbidden();

        $this->assertSame(0, Tag::query()->count());
    }

    public function test_a_tag_needs_a_name(): void
    {
        $owner = $this->createUserWithWorkspace();
        $task = $this->createTask($this->createProject($owner), $owner);

        $this->actingAs($owner)->postJson("/api/v1/tasks/{$task->id}/tags", ['name' => '   '])->assertJsonValidationErrors('name');
    }

    private function addMember(User $owner): User
    {
        $member = User::factory()->create();
        $owner->currentWorkspace->members()->attach($member->id, ['role' => 'member', 'status' => 'active', 'joined_at' => now()]);
        $member->notificationPreference()->create();
        $member->update(['current_workspace_id' => $owner->current_workspace_id]);

        return $member;
    }

    private function createUserWithWorkspace(): User
    {
        return app(CreateUserWithWorkspace::class)->handle(['name' => 'Tag Owner', 'email' => 'owner@example.com', 'password' => 'password', 'workspace_name' => 'Tags', 'timezone' => 'UTC']);
    }

    /** @param array<string, mixed> $attributes */
    private function createProject(User $owner, array $attributes = []): Project
    {
        $project = Project::factory()->create(['workspace_id' => $owner->current_workspace_id, 'owner_id' => $owner->id, 'status' => 'on_track', ...$attributes]);
        $project->sections()->create(['name' => 'General', 'position' => 0]);

        return $project;
    }

    private function createTask(Project $project, User $creator): Task
    {
        return Task::factory()->create(['project_id' => $project->id, 'workspace_id' => $project->workspace_id, 'creator_id' => $creator->id, 'title' => 'Tagged task', 'status' => 'not_started', 'priority' => 'medium']);
    }
}
