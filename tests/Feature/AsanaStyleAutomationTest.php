<?php

namespace Tests\Feature;

use App\Actions\CreateUserWithWorkspace;
use App\Models\AutomationRule;
use App\Models\Project;
use App\Models\ProjectSection;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskAssigned;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class AsanaStyleAutomationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $owner;

    private Project $project;

    private ProjectSection $todo;

    private ProjectSection $doing;

    private ProjectSection $done;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = app(CreateUserWithWorkspace::class)->handle(['name' => 'Rule Owner', 'email' => 'owner@example.com', 'password' => 'password', 'workspace_name' => 'Rules', 'timezone' => 'UTC']);
        $this->project = Project::factory()->create(['workspace_id' => $this->owner->current_workspace_id, 'owner_id' => $this->owner->id, 'status' => 'on_track']);
        $this->todo = $this->project->sections()->create(['name' => 'To do', 'position' => 0]);
        $this->doing = $this->project->sections()->create(['name' => 'Doing', 'position' => 1]);
        $this->done = $this->project->sections()->create(['name' => 'Done', 'position' => 2]);
    }

    public function test_sections_named_done_complete_their_tasks_by_default(): void
    {
        $this->assertTrue($this->done->refresh()->completes_tasks);
        $this->assertFalse($this->todo->refresh()->completes_tasks);
        $this->assertTrue($this->project->sections()->create(['name' => ' Completed ', 'position' => 3])->refresh()->completes_tasks);
    }

    public function test_completing_a_task_moves_it_to_done_and_reopening_moves_it_back(): void
    {
        $task = $this->task(['section_id' => $this->doing->id]);

        $this->actingAs($this->owner)->patchJson("/api/v1/tasks/{$task->id}", ['status' => 'complete'])
            ->assertOk()->assertJsonPath('data.section_id', $this->done->id);

        $this->actingAs($this->owner)->patchJson("/api/v1/tasks/{$task->id}", ['status' => 'not_started'])
            ->assertOk()->assertJsonPath('data.section_id', $this->todo->id);
        $this->assertNull($task->refresh()->completed_at);
    }

    public function test_moving_a_task_into_done_completes_it_and_fires_completion_rules(): void
    {
        $task = $this->task(['section_id' => $this->todo->id]);
        $this->rule('task_completed', null, 'add_comment', 'Thanks for finishing this!');

        $this->actingAs($this->owner)->patchJson("/api/v1/tasks/{$task->id}", ['section_id' => $this->done->id])
            ->assertOk()->assertJsonPath('data.status', 'complete');

        $this->assertNotNull($task->refresh()->completed_at);
        $this->assertSame('Thanks for finishing this!', $task->comments()->value('body'));
    }

    public function test_a_task_added_without_a_section_goes_into_the_first_open_section(): void
    {
        $this->done->update(['position' => 0]);
        $this->todo->update(['position' => 1]);
        $this->doing->update(['position' => 2]);

        $this->actingAs($this->owner)->postJson("/api/v1/projects/{$this->project->id}/tasks", ['title' => 'Fresh idea'])
            ->assertCreated()->assertJsonPath('data.section_id', $this->todo->id)->assertJsonPath('data.status', 'not_started');
    }

    public function test_a_task_added_to_done_starts_complete(): void
    {
        $this->actingAs($this->owner)->postJson("/api/v1/projects/{$this->project->id}/tasks", ['title' => 'Already shipped', 'section_id' => $this->done->id])
            ->assertCreated()->assertJsonPath('data.status', 'complete');
    }

    public function test_turning_off_mark_complete_stops_the_section_from_completing_tasks(): void
    {
        $this->actingAs($this->owner)->patchJson("/api/v1/sections/{$this->done->id}", ['completes_tasks' => false])
            ->assertOk()->assertJsonPath('data.completes_tasks', false);
        $task = $this->task(['section_id' => $this->todo->id]);

        $this->actingAs($this->owner)->patchJson("/api/v1/tasks/{$task->id}", ['status' => 'complete'])
            ->assertOk()->assertJsonPath('data.section_id', $this->todo->id);
    }

    public function test_sections_can_be_renamed_reordered_and_deleted_without_losing_tasks(): void
    {
        $task = $this->task(['section_id' => $this->doing->id]);

        $this->actingAs($this->owner)->patchJson("/api/v1/sections/{$this->doing->id}", ['name' => 'In review', 'position' => 0])->assertOk();
        $this->assertSame(['In review', 'To do', 'Done'], $this->project->sections()->pluck('name')->all());

        $this->actingAs($this->owner)->deleteJson("/api/v1/sections/{$this->doing->id}")->assertNoContent();
        $this->assertSame($this->todo->id, $task->refresh()->section_id);
    }

    public function test_viewers_cannot_change_sections(): void
    {
        $viewer = User::factory()->create();
        $this->owner->currentWorkspace->members()->attach($viewer->id, ['role' => 'member', 'status' => 'active', 'joined_at' => now()]);
        $viewer->update(['current_workspace_id' => $this->owner->current_workspace_id]);
        $this->project->members()->attach($viewer->id, ['role' => 'viewer']);

        $this->actingAs($viewer)->patchJson("/api/v1/sections/{$this->done->id}", ['name' => 'Nope'])->assertForbidden();
        $this->actingAs($viewer)->deleteJson("/api/v1/sections/{$this->done->id}")->assertForbidden();
    }

    public function test_moved_to_section_rule_assigns_and_sets_a_due_date(): void
    {
        $this->rule('moved_to_section', (string) $this->doing->id, 'assign_to', (string) $this->owner->id);
        $this->rule('moved_to_section', (string) $this->doing->id, 'set_due_in_days', '3');
        $this->rule('moved_to_section', (string) $this->todo->id, 'set_priority', 'urgent');
        $task = $this->task(['section_id' => $this->todo->id]);

        $this->actingAs($this->owner)->patchJson("/api/v1/tasks/{$task->id}", ['section_id' => $this->doing->id])->assertOk();

        $task->refresh();
        $this->assertSame($this->owner->id, $task->assignee_id);
        $this->assertSame(today()->addDays(3)->toDateString(), $task->due_date->toDateString());
        $this->assertSame('medium', $task->priority);
    }

    public function test_a_rule_that_marks_a_task_complete_also_moves_it_to_done(): void
    {
        $this->rule('priority_changed', 'low', 'mark_complete');
        $task = $this->task(['section_id' => $this->todo->id]);

        $this->actingAs($this->owner)->patchJson("/api/v1/tasks/{$task->id}", ['priority' => 'low'])->assertOk();

        $this->assertSame('complete', $task->refresh()->status);
        $this->assertSame($this->done->id, $task->section_id);
    }

    public function test_reopening_a_task_runs_marked_incomplete_rules(): void
    {
        $this->rule('task_incomplete', null, 'add_comment', 'Reopened, please re-check.');
        $task = $this->task(['section_id' => $this->done->id, 'status' => 'complete', 'completed_at' => now()]);

        $this->actingAs($this->owner)->patchJson("/api/v1/tasks/{$task->id}", ['status' => 'in_progress'])->assertOk();

        $this->assertSame('Reopened, please re-check.', $task->comments()->value('body'));
    }

    public function test_finishing_the_last_subtask_can_complete_the_parent(): void
    {
        $this->rule('subtasks_completed', null, 'mark_complete');
        $parent = $this->task(['section_id' => $this->doing->id]);
        $first = $this->task(['parent_id' => $parent->id, 'status' => 'complete']);
        $last = $this->task(['parent_id' => $parent->id]);

        $this->actingAs($this->owner)->patchJson("/api/v1/tasks/{$last->id}", ['status' => 'complete'])->assertOk();

        $this->assertSame('complete', $parent->refresh()->status);
        $this->assertSame($this->done->id, $parent->section_id);
        $this->assertNull($first->refresh()->section_id);
    }

    public function test_a_comment_can_trigger_a_rule(): void
    {
        $this->rule('comment_added', null, 'set_status', 'in_progress');
        $task = $this->task(['section_id' => $this->todo->id]);

        $this->actingAs($this->owner)->postJson("/api/v1/tasks/{$task->id}/comments", ['body' => 'Starting on this'])->assertCreated();

        $this->assertSame('in_progress', $task->refresh()->status);
    }

    public function test_due_date_change_rule_adds_a_subtask(): void
    {
        $this->rule('due_date_changed', null, 'add_subtask', 'Confirm the new date with the client');
        $task = $this->task(['section_id' => $this->todo->id]);

        $this->actingAs($this->owner)->patchJson("/api/v1/tasks/{$task->id}", ['due_date' => today()->addMonth()->toDateString()])->assertOk();

        $this->assertSame(['Confirm the new date with the client'], $task->subtasks()->pluck('title')->all());
    }

    public function test_daily_date_rules_handle_approaching_and_overdue_tasks(): void
    {
        $this->rule('due_soon', '2', 'set_priority', 'high');
        $this->rule('task_overdue', null, 'move_to_section', (string) $this->doing->id);
        $soon = $this->task(['section_id' => $this->todo->id, 'due_date' => today()->addDays(2)]);
        $later = $this->task(['section_id' => $this->todo->id, 'due_date' => today()->addDays(5)]);
        $overdue = $this->task(['section_id' => $this->todo->id, 'due_date' => today()->subDay()]);
        $finished = $this->task(['section_id' => $this->done->id, 'status' => 'complete', 'due_date' => today()->subDay()]);

        $this->artisan('tasks:run-date-rules')->assertSuccessful();

        $this->assertSame('high', $soon->refresh()->priority);
        $this->assertSame('medium', $later->refresh()->priority);
        $this->assertSame($this->doing->id, $overdue->refresh()->section_id);
        $this->assertSame($this->done->id, $finished->refresh()->section_id);
    }

    public function test_a_rule_can_move_a_task_to_another_project_or_clear_its_assignee_and_date(): void
    {
        $archive = Project::factory()->create(['workspace_id' => $this->owner->current_workspace_id, 'owner_id' => $this->owner->id]);
        $archiveInbox = $archive->sections()->create(['name' => 'Inbox', 'position' => 0]);
        $this->rule('status_changed', 'blocked', 'move_to_project', (string) $archive->id);
        $this->rule('status_changed', 'blocked', 'unassign');
        $this->rule('status_changed', 'blocked', 'clear_due_date');
        $task = $this->task(['section_id' => $this->todo->id, 'assignee_id' => $this->owner->id]);
        $subtask = $this->task(['parent_id' => $task->id]);

        $this->actingAs($this->owner)->patchJson("/api/v1/tasks/{$task->id}", ['status' => 'blocked'])->assertOk();

        $task->refresh();
        $this->assertSame([$archive->id, $archiveInbox->id, null, null], [$task->project_id, $task->section_id, $task->assignee_id, $task->due_date]);
        $this->assertSame($archive->id, $subtask->refresh()->project_id);
    }

    public function test_actions_that_need_a_value_reject_rules_without_one(): void
    {
        $this->actingAs($this->owner)->postJson("/api/v1/projects/{$this->project->id}/rules", ['name' => 'Bad', 'trigger' => 'task_created', 'action' => 'add_subtask'])
            ->assertUnprocessable()->assertJsonValidationErrors('action_value');

        $this->actingAs($this->owner)->postJson("/api/v1/projects/{$this->project->id}/rules", ['name' => 'Close it', 'trigger' => 'moved_to_section', 'trigger_value' => (string) $this->done->id, 'action' => 'unassign'])
            ->assertCreated();
    }

    public function test_task_emails_link_to_the_task_inside_its_project(): void
    {
        $task = $this->task();
        $expected = route('projects.open', ['workspace' => $this->owner->currentWorkspace->slug, 'project' => $this->project->id, 'task' => $task->id]);

        $this->assertSame($expected, (new TaskAssigned($task))->toMail($this->owner)->actionUrl);
    }

    public function test_older_task_links_forward_members_to_the_task_but_not_guests_or_outsiders(): void
    {
        $task = $this->task();
        $outsider = User::factory()->create();

        $this->actingAs($this->owner)->get('/app?task='.$task->id)->assertRedirect($task->appUrl());
        $this->actingAs($outsider)->get('/app?task='.$task->id)->assertOk()->assertViewIs('app');
        auth()->logout();
        $this->get('/app?task='.$task->id)->assertOk()->assertViewIs('app');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function task(array $attributes = []): Task
    {
        return Task::factory()->create(['project_id' => $this->project->id, 'workspace_id' => $this->project->workspace_id, 'creator_id' => $this->owner->id, 'status' => 'not_started', 'priority' => 'medium', ...$attributes]);
    }

    private function rule(string $trigger, ?string $triggerValue, string $action, ?string $actionValue = null): AutomationRule
    {
        return $this->project->automationRules()->create(['creator_id' => $this->owner->id, 'name' => "{$trigger} to {$action}", 'trigger' => $trigger, 'trigger_value' => $triggerValue, 'action' => $action, 'action_value' => $actionValue, 'is_active' => true]);
    }
}
