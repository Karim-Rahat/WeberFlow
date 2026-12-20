<?php

namespace Tests\Feature;

use App\Actions\CreateUserWithWorkspace;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class ProjectFavoriteTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_starring_a_project_marks_it_as_a_favorite_in_the_project_list_and_details(): void
    {
        $owner = $this->createUserWithWorkspace();
        $starred = $this->createProject($owner, ['name' => 'Launch']);
        $other = $this->createProject($owner, ['name' => 'Roadmap']);

        $this->actingAs($owner)->putJson("/api/v1/projects/{$starred->id}/favorite")
            ->assertOk()->assertJsonPath('data.is_favorite', true);

        $projects = collect($this->actingAs($owner)->getJson("/api/v1/workspaces/{$owner->current_workspace_id}/projects")->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($projects[$starred->id]['is_favorite']);
        $this->assertFalse($projects[$other->id]['is_favorite']);

        $this->actingAs($owner)->getJson("/api/v1/projects/{$starred->id}")->assertOk()->assertJsonPath('data.is_favorite', true);
    }

    public function test_starring_twice_keeps_a_single_favorite(): void
    {
        $owner = $this->createUserWithWorkspace();
        $project = $this->createProject($owner);

        $this->actingAs($owner)->putJson("/api/v1/projects/{$project->id}/favorite")->assertOk();
        $this->actingAs($owner)->putJson("/api/v1/projects/{$project->id}/favorite")->assertOk();

        $this->assertDatabaseCount('project_favorites', 1);
    }

    public function test_unstarring_a_project_removes_it_from_favorites(): void
    {
        $owner = $this->createUserWithWorkspace();
        $project = $this->createProject($owner);
        $project->favoritedBy()->attach($owner->id);

        $this->actingAs($owner)->deleteJson("/api/v1/projects/{$project->id}/favorite")
            ->assertOk()->assertJsonPath('data.is_favorite', false);

        $this->actingAs($owner)->getJson("/api/v1/projects/{$project->id}")->assertOk()->assertJsonPath('data.is_favorite', false);
    }

    public function test_favorites_belong_to_the_person_who_starred_them(): void
    {
        $owner = $this->createUserWithWorkspace();
        $member = $this->addMember($owner);
        $project = $this->createProject($owner);

        $this->actingAs($owner)->putJson("/api/v1/projects/{$project->id}/favorite")->assertOk();

        $this->actingAs($member)->getJson("/api/v1/projects/{$project->id}")->assertOk()->assertJsonPath('data.is_favorite', false);
    }

    public function test_a_private_project_the_person_cannot_open_cannot_be_starred(): void
    {
        $owner = $this->createUserWithWorkspace();
        $member = $this->addMember($owner);
        $private = $this->createProject($owner, ['privacy' => 'private']);

        $this->actingAs($member)->putJson("/api/v1/projects/{$private->id}/favorite")->assertForbidden();

        $this->assertDatabaseCount('project_favorites', 0);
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
        return app(CreateUserWithWorkspace::class)->handle(['name' => 'Favorite Owner', 'email' => 'owner@example.com', 'password' => 'password', 'workspace_name' => 'Favorites', 'timezone' => 'UTC']);
    }

    /** @param array<string, mixed> $attributes */
    private function createProject(User $owner, array $attributes = []): Project
    {
        $project = Project::factory()->create(['workspace_id' => $owner->current_workspace_id, 'owner_id' => $owner->id, 'status' => 'on_track', ...$attributes]);
        $project->sections()->create(['name' => 'General', 'position' => 0]);

        return $project;
    }
}
