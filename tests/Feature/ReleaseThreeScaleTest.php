<?php

namespace Tests\Feature;

use App\Actions\CreateUserWithWorkspace;
use App\Models\AutomationRule;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Notifications\ApprovalDecided;
use App\Notifications\TaskDueSoon;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ReleaseThreeScaleTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_private_project_is_hidden_from_members_who_were_not_added(): void
    {
        [$owner, $member] = $this->workspaceWithMember();
        $private = $this->createProject($owner, ['name' => 'Secret launch', 'privacy' => 'private']);
        $open = $this->createProject($owner, ['name' => 'Open roadmap']);

        $this->actingAs($member)->getJson("/api/v1/workspaces/{$owner->current_workspace_id}/projects")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $open->id);
        $this->actingAs($member)->getJson("/api/v1/projects/{$private->id}")->assertForbidden();
    }

    public function test_adding_member_to_private_project_grants_access(): void
    {
        [$owner, $member] = $this->workspaceWithMember();
        $private = $this->createProject($owner, ['privacy' => 'private']);

        $this->actingAs($owner)->postJson("/api/v1/projects/{$private->id}/members", ['user_id' => $member->id, 'role' => 'editor'])->assertCreated();

        $this->actingAs($member)->getJson("/api/v1/projects/{$private->id}")->assertOk();
    }

    public function test_guest_only_sees_projects_they_were_added_to(): void
    {
        [$owner, $guest] = $this->workspaceWithMember('guest');
        $shared = $this->createProject($owner);
        $this->createProject($owner);
        $shared->members()->attach($guest->id, ['role' => 'commenter']);

        $this->actingAs($guest)->getJson("/api/v1/workspaces/{$owner->current_workspace_id}/projects")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $shared->id);
    }

    public function test_commenter_can_comment_but_cannot_edit_tasks(): void
    {
        [$owner, $member] = $this->workspaceWithMember();
        $project = $this->createProject($owner);
        $project->members()->attach($member->id, ['role' => 'commenter']);
        $task = $this->createTask($project, $owner);

        $this->actingAs($member)->postJson("/api/v1/tasks/{$task->id}/comments", ['body' => 'Looks good'])->assertCreated();
        $this->actingAs($member)->patchJson("/api/v1/tasks/{$task->id}", ['title' => 'Changed'])->assertForbidden();
        $this->assertSame('Original task', $task->fresh()->title);
    }

    public function test_viewer_cannot_comment(): void
    {
        [$owner, $member] = $this->workspaceWithMember();
        $project = $this->createProject($owner);
        $project->members()->attach($member->id, ['role' => 'viewer']);
        $task = $this->createTask($project, $owner);

        $this->actingAs($member)->postJson("/api/v1/tasks/{$task->id}/comments", ['body' => 'Hello'])->assertForbidden();
    }

    public function test_workspace_member_can_add_tasks_to_workspace_project(): void
    {
        [$owner, $member] = $this->workspaceWithMember();
        $project = $this->createProject($owner);

        $this->actingAs($member)->postJson("/api/v1/projects/{$project->id}/tasks", ['title' => 'Member task'])->assertCreated();
    }

    public function test_admin_creates_team_and_adds_member(): void
    {
        [$owner, $member] = $this->workspaceWithMember();

        $teamId = $this->actingAs($owner)->postJson("/api/v1/workspaces/{$owner->current_workspace_id}/teams", ['name' => 'Design'])->assertCreated()->json('data.id');
        $this->actingAs($owner)->postJson("/api/v1/teams/{$teamId}/members", ['user_id' => $member->id])->assertCreated()->assertJsonCount(2, 'data.members');

        $this->actingAs($member)->postJson("/api/v1/workspaces/{$owner->current_workspace_id}/teams", ['name' => 'Rogue'])->assertForbidden();
    }

    public function test_team_page_shows_people_and_only_the_projects_each_person_can_open(): void
    {
        [$owner, $member] = $this->workspaceWithMember();
        $teamId = $this->actingAs($owner)->postJson("/api/v1/workspaces/{$owner->current_workspace_id}/teams", ['name' => 'Design', 'description' => 'Brand and product design'])->json('data.id');
        $open = $this->createProject($owner, ['name' => 'Website', 'team_id' => $teamId]);
        $this->createProject($owner, ['name' => 'Hiring plan', 'team_id' => $teamId, 'privacy' => 'private']);

        $this->actingAs($owner)->getJson("/api/v1/teams/{$teamId}")
            ->assertOk()
            ->assertJsonPath('data.description', 'Brand and product design')
            ->assertJsonPath('data.members.0.role', 'lead')
            ->assertJsonCount(2, 'data.projects');
        $this->actingAs($member)->getJson("/api/v1/teams/{$teamId}")
            ->assertOk()
            ->assertJsonPath('data.projects', [['id' => $open->id, 'name' => 'Website', 'status' => $open->status]]);
        $this->actingAs(User::factory()->create())->getJson("/api/v1/teams/{$teamId}")->assertForbidden();
    }

    public function test_sharing_a_private_project_with_a_team_gives_everyone_on_it_that_role(): void
    {
        [$owner, $member] = $this->workspaceWithMember();
        $outsider = $this->addMember($owner, 'member');
        $project = $this->createProject($owner, ['privacy' => 'private']);
        $teamId = $this->actingAs($owner)->postJson("/api/v1/workspaces/{$owner->current_workspace_id}/teams", ['name' => 'Design'])->json('data.id');
        $this->actingAs($owner)->postJson("/api/v1/teams/{$teamId}/members", ['user_id' => $member->id])->assertCreated();

        $this->actingAs($member)->getJson("/api/v1/projects/{$project->id}")->assertForbidden();
        $this->actingAs($owner)->postJson("/api/v1/projects/{$project->id}/teams", ['team_id' => $teamId, 'role' => 'viewer'])
            ->assertCreated()
            ->assertJsonPath('data.0.role', 'viewer')
            ->assertJsonPath('data.0.members_count', 2)
            ->assertJsonCount(0, 'available');

        $this->actingAs($member)->getJson("/api/v1/projects/{$project->id}")->assertOk();
        $this->assertSame('viewer', $project->fresh()->projectRoleFor($member));
        $this->assertFalse($member->can('update', $project->fresh()));
        $this->assertContains($project->id, Project::query()->visibleTo($member, $owner->currentWorkspace)->pluck('id')->all());
        $this->actingAs($outsider)->getJson("/api/v1/projects/{$project->id}")->assertForbidden();

        $project->members()->attach($member->id, ['role' => 'editor']);
        $this->assertSame('editor', $project->fresh()->projectRoleFor($member), 'A role given to the person directly wins over the team role.');

        $this->actingAs($member)->deleteJson("/api/v1/projects/{$project->id}/teams/{$teamId}")->assertForbidden();
        $this->actingAs($owner)->deleteJson("/api/v1/projects/{$project->id}/teams/{$teamId}")->assertNoContent();
        $this->assertSame(0, $project->teams()->count());
    }

    public function test_project_status_update_changes_project_status(): void
    {
        $owner = $this->createUserWithWorkspace();
        $project = $this->createProject($owner);

        $this->actingAs($owner)->postJson("/api/v1/projects/{$project->id}/status-updates", ['status' => 'at_risk', 'title' => 'Vendor delay', 'body' => 'Printing slipped a week.'])
            ->assertCreated()->assertJsonPath('data.author.id', $owner->id);

        $this->assertSame('at_risk', $project->fresh()->status);
        $this->actingAs($owner)->getJson("/api/v1/projects/{$project->id}/status-updates")->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_project_message_board_respects_privacy_and_viewer_role(): void
    {
        [$owner, $member] = $this->workspaceWithMember();
        $private = $this->createProject($owner, ['privacy' => 'private']);

        $this->actingAs($owner)->postJson("/api/v1/projects/{$private->id}/messages", ['body' => 'Private plan'])->assertCreated();
        $this->actingAs($member)->getJson("/api/v1/projects/{$private->id}/messages")->assertForbidden();

        $private->members()->attach($member->id, ['role' => 'viewer']);

        $this->actingAs($member)->getJson("/api/v1/projects/{$private->id}/messages")->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($member)->postJson("/api/v1/projects/{$private->id}/messages", ['body' => 'Can I post?'])->assertForbidden();
    }

    public function test_portfolio_reports_progress_of_its_projects(): void
    {
        $owner = $this->createUserWithWorkspace();
        $project = $this->createProject($owner);
        $this->createTask($project, $owner, ['status' => 'complete']);
        $this->createTask($project, $owner);

        $response = $this->actingAs($owner)->postJson("/api/v1/workspaces/{$owner->current_workspace_id}/portfolios", ['name' => 'Q4 launches', 'project_ids' => [$project->id]]);

        $response->assertCreated()->assertJsonPath('data.progress', 50)->assertJsonPath('data.projects.0.progress', 50);
    }

    public function test_portfolio_hides_private_projects_the_viewer_cannot_see(): void
    {
        [$owner, $member] = $this->workspaceWithMember();
        $private = $this->createProject($owner, ['privacy' => 'private']);
        $portfolioId = $this->actingAs($owner)->postJson("/api/v1/workspaces/{$owner->current_workspace_id}/portfolios", ['name' => 'Mixed', 'project_ids' => [$private->id]])->json('data.id');

        $this->actingAs($member)->getJson("/api/v1/portfolios/{$portfolioId}")->assertOk()->assertJsonCount(0, 'data.projects');
    }

    public function test_goal_progress_follows_supporting_projects_and_numeric_targets(): void
    {
        $owner = $this->createUserWithWorkspace();
        $project = $this->createProject($owner);
        $this->createTask($project, $owner, ['status' => 'complete']);
        $workspaceId = $owner->current_workspace_id;

        $projectGoal = $this->actingAs($owner)->postJson("/api/v1/workspaces/{$workspaceId}/goals", ['title' => 'Ship the launch', 'project_ids' => [$project->id]]);
        $numberGoal = $this->actingAs($owner)->postJson("/api/v1/workspaces/{$workspaceId}/goals", ['title' => 'Grow revenue', 'metric' => 'currency', 'start_value' => 0, 'target_value' => 200, 'current_value' => 50]);

        $projectGoal->assertCreated()->assertJsonPath('data.progress', 100);
        $numberGoal->assertCreated()->assertJsonPath('data.progress', 25);
    }

    public function test_parent_goal_averages_its_subgoals(): void
    {
        $owner = $this->createUserWithWorkspace();
        $workspaceId = $owner->current_workspace_id;
        $parentId = $this->actingAs($owner)->postJson("/api/v1/workspaces/{$workspaceId}/goals", ['title' => 'Company goal', 'metric' => 'subgoals'])->json('data.id');
        $this->actingAs($owner)->postJson("/api/v1/workspaces/{$workspaceId}/goals", ['title' => 'Half', 'metric' => 'percent', 'target_value' => 100, 'current_value' => 50, 'parent_id' => $parentId]);
        $this->actingAs($owner)->postJson("/api/v1/workspaces/{$workspaceId}/goals", ['title' => 'Done', 'metric' => 'percent', 'target_value' => 100, 'current_value' => 100, 'parent_id' => $parentId]);

        $goals = collect($this->actingAs($owner)->getJson("/api/v1/workspaces/{$workspaceId}/goals")->assertOk()->json('data'));

        $this->assertSame(75, $goals->firstWhere('id', $parentId)['progress']);
    }

    public function test_member_cannot_edit_someone_elses_goal(): void
    {
        [$owner, $member] = $this->workspaceWithMember();
        $goalId = $this->actingAs($owner)->postJson("/api/v1/workspaces/{$owner->current_workspace_id}/goals", ['title' => 'Owner goal'])->json('data.id');

        $this->actingAs($member)->patchJson("/api/v1/goals/{$goalId}", ['title' => 'Hijacked'])->assertForbidden();
    }

    public function test_time_can_be_logged_and_timer_started_and_stopped(): void
    {
        $owner = $this->createUserWithWorkspace();
        $project = $this->createProject($owner);
        $task = $this->createTask($project, $owner);
        $other = $this->createTask($project, $owner, ['title' => 'Other task']);

        $this->actingAs($owner)->postJson("/api/v1/tasks/{$task->id}/time-entries", ['minutes' => 45, 'note' => 'Drafting'])->assertCreated();
        $this->actingAs($owner)->postJson("/api/v1/tasks/{$task->id}/timer")->assertCreated();
        $this->travel(10)->minutes();
        $this->actingAs($owner)->postJson("/api/v1/tasks/{$other->id}/timer")->assertCreated();
        $this->actingAs($owner)->deleteJson('/api/v1/timer')->assertOk();

        $this->assertSame(55, (int) $task->timeEntries()->sum('minutes'));
        $this->actingAs($owner)->getJson('/api/v1/timer')->assertOk()->assertJsonPath('data', null);
        $this->actingAs($owner)->getJson("/api/v1/tasks/{$task->id}")->assertJsonPath('data.tracked_minutes', 55);
    }

    public function test_approver_approves_task_and_requester_is_notified(): void
    {
        Notification::fake();
        [$owner, $member] = $this->workspaceWithMember();
        $project = $this->createProject($owner);
        $taskId = $this->actingAs($owner)->postJson("/api/v1/projects/{$project->id}/tasks", ['title' => 'Approve budget', 'type' => 'approval', 'assignee_id' => $member->id])
            ->assertCreated()->assertJsonPath('data.approval_status', 'pending')->json('data.id');

        $this->actingAs($member)->postJson("/api/v1/tasks/{$taskId}/approval", ['decision' => 'approved'])
            ->assertOk()->assertJsonPath('data.approval_status', 'approved')->assertJsonPath('data.status', 'complete');

        Notification::assertSentTo($owner, ApprovalDecided::class);
    }

    public function test_only_assigned_approver_can_decide(): void
    {
        [$owner, $member] = $this->workspaceWithMember();
        $outsider = $this->addMember($owner, 'member');
        $project = $this->createProject($owner);
        $task = $this->createTask($project, $owner, ['type' => 'approval', 'approval_status' => 'pending', 'assignee_id' => $member->id]);

        $this->actingAs($outsider)->postJson("/api/v1/tasks/{$task->id}/approval", ['decision' => 'approved'])->assertForbidden();
        $this->assertSame('pending', $task->fresh()->approval_status);
    }

    public function test_rule_assigns_new_tasks_and_completed_rule_moves_section(): void
    {
        [$owner, $member] = $this->workspaceWithMember();
        $project = $this->createProject($owner);
        $done = $project->sections()->create(['name' => 'Done', 'position' => 1]);
        $this->actingAs($owner)->postJson("/api/v1/projects/{$project->id}/rules", ['name' => 'Route intake', 'trigger' => 'task_created', 'action' => 'assign_to', 'action_value' => (string) $member->id])->assertCreated();
        $this->actingAs($owner)->postJson("/api/v1/projects/{$project->id}/rules", ['name' => 'Archive done', 'trigger' => 'task_completed', 'action' => 'move_to_section', 'action_value' => (string) $done->id])->assertCreated();

        $taskId = $this->actingAs($owner)->postJson("/api/v1/projects/{$project->id}/tasks", ['title' => 'New request'])->assertCreated()->assertJsonPath('data.assignee.id', $member->id)->json('data.id');
        $this->actingAs($owner)->patchJson("/api/v1/tasks/{$taskId}", ['status' => 'complete'])->assertOk()->assertJsonPath('data.section_id', $done->id);

        $this->assertSame(1, AutomationRule::query()->where('name', 'Archive done')->value('run_count'));
    }

    public function test_status_rule_only_runs_for_matching_value(): void
    {
        $owner = $this->createUserWithWorkspace();
        $project = $this->createProject($owner);
        $task = $this->createTask($project, $owner);
        $project->automationRules()->create(['creator_id' => $owner->id, 'name' => 'Escalate blocked', 'trigger' => 'status_changed', 'trigger_value' => 'blocked', 'action' => 'set_priority', 'action_value' => 'urgent']);

        $this->actingAs($owner)->patchJson("/api/v1/tasks/{$task->id}", ['status' => 'in_progress'])->assertJsonPath('data.priority', 'medium');
        $this->actingAs($owner)->patchJson("/api/v1/tasks/{$task->id}", ['status' => 'blocked'])->assertJsonPath('data.priority', 'urgent');
    }

    public function test_only_project_managers_create_rules(): void
    {
        [$owner, $member] = $this->workspaceWithMember();
        $project = $this->createProject($owner);

        $this->actingAs($member)->postJson("/api/v1/projects/{$project->id}/rules", ['name' => 'Nope', 'trigger' => 'task_created', 'action' => 'set_priority', 'action_value' => 'high'])->assertForbidden();
    }

    public function test_dashboard_counts_only_the_users_own_open_work(): void
    {
        [$owner, $member] = $this->workspaceWithMember();
        $project = $this->createProject($owner);
        $this->createTask($project, $owner, ['assignee_id' => $owner->id, 'due_date' => today()]);
        $this->createTask($project, $owner, ['assignee_id' => $owner->id, 'due_date' => today()->subDays(2)]);
        $this->createTask($project, $owner, ['assignee_id' => $member->id, 'due_date' => today()]);

        $this->actingAs($owner)->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('data.metrics.due_today', 1)
            ->assertJsonPath('data.metrics.overdue', 1)
            ->assertJsonPath('data.metrics.active_projects', 1)
            ->assertJsonCount(2, 'data.my_tasks');
    }

    public function test_dashboard_lists_task_tabs_people_and_tasks_assigned_to_others(): void
    {
        [$owner, $member] = $this->workspaceWithMember();
        $project = $this->createProject($owner);
        $project->members()->attach($member->id, ['role' => 'editor']);
        $this->createTask($project, $owner, ['title' => 'Upcoming', 'assignee_id' => $owner->id, 'due_date' => today()->addDay()]);
        $this->createTask($project, $owner, ['title' => 'Late', 'assignee_id' => $owner->id, 'due_date' => today()->subDays(3)]);
        $this->createTask($project, $owner, ['title' => 'Finished', 'assignee_id' => $owner->id, 'status' => 'complete', 'completed_at' => now()]);
        $this->createTask($project, $owner, ['title' => 'Handed off', 'assignee_id' => $member->id, 'due_date' => today()->subDay()]);
        $this->createTask($project, $member, ['title' => 'Not mine to track', 'assignee_id' => $member->id]);

        $response = $this->actingAs($owner)->getJson('/api/v1/dashboard?period=month')
            ->assertOk()
            ->assertJsonPath('data.period', 'month')
            ->assertJsonPath('data.summary.completed', 1)
            ->assertJsonPath('data.summary.collaborators', 1)
            ->assertJsonPath('data.task_tabs.upcoming.0.title', 'Upcoming')
            ->assertJsonPath('data.task_tabs.overdue.0.title', 'Late')
            ->assertJsonPath('data.task_tabs.completed.0.title', 'Finished')
            ->assertJsonCount(1, 'data.assigned_by_me')
            ->assertJsonPath('data.assigned_by_me.0.title', 'Handed off')
            ->assertJsonPath('data.assigned_by_me.0.assignee.id', $member->id);

        $memberRow = collect($response->json('data.people'))->firstWhere('id', $member->id);
        $this->assertSame(['overdue' => 1, 'completed' => 0, 'upcoming' => 1], ['overdue' => $memberRow['overdue'], 'completed' => $memberRow['completed'], 'upcoming' => $memberRow['upcoming']]);

        $this->actingAs($owner)->getJson('/api/v1/dashboard?period=year')->assertUnprocessable();
    }

    public function test_report_groups_tasks_and_can_be_saved(): void
    {
        $owner = $this->createUserWithWorkspace();
        $project = $this->createProject($owner);
        $this->createTask($project, $owner, ['priority' => 'high', 'status' => 'complete']);
        $this->createTask($project, $owner, ['priority' => 'high', 'due_date' => today()->subDay()]);
        $this->createTask($project, $owner, ['priority' => 'low']);
        $workspaceId = $owner->current_workspace_id;

        $this->actingAs($owner)->postJson("/api/v1/workspaces/{$workspaceId}/reports/run", ['group_by' => 'priority'])
            ->assertOk()
            ->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.overdue', 1)
            ->assertJsonPath('data.buckets.0.label', 'High')
            ->assertJsonPath('data.buckets.0.completed', 1);

        $reportId = $this->actingAs($owner)->postJson("/api/v1/workspaces/{$workspaceId}/reports", ['name' => 'High priority', 'group_by' => 'status', 'filters' => ['priority' => 'high']])->assertCreated()->json('data.id');
        $this->actingAs($owner)->getJson("/api/v1/reports/{$reportId}")->assertOk()->assertJsonPath('data.result.total', 2);
    }

    public function test_due_reminders_are_sent_once_per_task(): void
    {
        Notification::fake();
        $owner = $this->createUserWithWorkspace();
        $project = $this->createProject($owner);
        $this->createTask($project, $owner, ['assignee_id' => $owner->id, 'due_date' => today()->addDay()]);
        $this->createTask($project, $owner, ['assignee_id' => $owner->id, 'due_date' => today()->addDays(5)]);
        $this->createTask($project, $owner, ['assignee_id' => $owner->id, 'due_date' => today(), 'status' => 'complete']);

        $this->artisan('tasks:send-due-reminders')->assertSuccessful();
        $this->artisan('tasks:send-due-reminders')->assertSuccessful();

        Notification::assertSentToTimes($owner, TaskDueSoon::class, 1);
    }

    /** @return array{0: User, 1: User} */
    private function workspaceWithMember(string $role = 'member'): array
    {
        $owner = $this->createUserWithWorkspace();

        return [$owner, $this->addMember($owner, $role)];
    }

    private function addMember(User $owner, string $role): User
    {
        $member = User::factory()->create();
        $owner->currentWorkspace->members()->attach($member->id, ['role' => $role, 'status' => 'active', 'joined_at' => now()]);
        $member->notificationPreference()->create();
        $member->update(['current_workspace_id' => $owner->current_workspace_id]);

        return $member;
    }

    private function createUserWithWorkspace(): User
    {
        return app(CreateUserWithWorkspace::class)->handle(['name' => 'Scale Owner', 'email' => 'owner@example.com', 'password' => 'password', 'workspace_name' => 'Release Three', 'timezone' => 'UTC']);
    }

    /** @param array<string, mixed> $attributes */
    private function createProject(User $owner, array $attributes = []): Project
    {
        $project = Project::factory()->create(['workspace_id' => $owner->current_workspace_id, 'owner_id' => $owner->id, 'status' => 'on_track', ...$attributes]);
        $project->sections()->create(['name' => 'General', 'position' => 0]);

        return $project;
    }

    /** @param array<string, mixed> $attributes */
    private function createTask(Project $project, User $creator, array $attributes = []): Task
    {
        return Task::factory()->create(['project_id' => $project->id, 'workspace_id' => $project->workspace_id, 'creator_id' => $creator->id, 'title' => 'Original task', 'status' => 'not_started', 'priority' => 'medium', ...$attributes]);
    }
}
