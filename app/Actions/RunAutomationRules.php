<?php

namespace App\Actions;

use App\Models\AutomationRule;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use DateTimeInterface;

class RunAutomationRules
{
    /**
     * Rules only run for changes made by people, never for changes made by other
     * rules, so one rule cannot set off a chain of rules.
     */
    private static bool $running = false;

    public function __construct(private readonly SyncTaskCompletionSection $syncTaskCompletionSection) {}

    /**
     * Run every active rule in the task's project that listens for the trigger.
     * A rule with a trigger value only runs when that value matches, for example
     * "status changed to blocked".
     *
     * @return int The number of rules that ran.
     */
    public function handle(Task $task, string $trigger, ?string $value = null): int
    {
        if (self::$running) {
            return 0;
        }

        $rules = AutomationRule::query()
            ->where('project_id', $task->project_id)
            ->where('trigger', $trigger)
            ->where('is_active', true)
            ->get()
            ->filter(fn (AutomationRule $rule): bool => $rule->trigger_value === null || $rule->trigger_value === '' || $rule->trigger_value === $value);

        if ($rules->isEmpty()) {
            return 0;
        }

        self::$running = true;

        try {
            foreach ($rules as $rule) {
                $before = ['status' => $task->status, 'section_id' => $task->section_id];
                $this->apply($rule, $task);
                $this->syncTaskCompletionSection->handle($task->refresh(), $before);
                $rule->forceFill(['run_count' => $rule->run_count + 1, 'last_run_at' => now()])->save();
                $task->activities()->create(['workspace_id' => $task->workspace_id, 'actor_id' => null, 'event' => 'rule.applied', 'metadata' => ['rule_id' => $rule->id, 'name' => $rule->name]]);
            }
        } finally {
            self::$running = false;
        }

        return $rules->count();
    }

    /**
     * Fire every trigger that matches what a person's update changed.
     *
     * @param  array{status?: string|null, section_id?: int|null, priority?: string|null, assignee_id?: int|null, due_date?: mixed}  $before
     */
    public function handleChanges(Task $task, array $before): void
    {
        $dueDate = fn (mixed $date): ?string => $date ? substr((string) ($date instanceof DateTimeInterface ? $date->format('Y-m-d') : $date), 0, 10) : null;

        // Compare against the task as the person left it, so changes made by the rules below do not fire more rules.
        $after = $task->only(['status', 'section_id', 'priority', 'assignee_id', 'due_date']);

        if ($after['section_id'] !== ($before['section_id'] ?? null) && $after['section_id']) {
            $this->handle($task, 'moved_to_section', (string) $after['section_id']);
        }

        if ($after['status'] !== ($before['status'] ?? null)) {
            $this->handle($task, 'status_changed', $after['status']);

            if ($after['status'] === 'complete') {
                $this->handle($task, 'task_completed');
                $this->handleParentCompletion($task);
            } elseif (($before['status'] ?? null) === 'complete') {
                $this->handle($task, 'task_incomplete');
            }
        }

        if (array_key_exists('priority', $before) && $after['priority'] !== $before['priority']) {
            $this->handle($task, 'priority_changed', $after['priority']);
        }

        if (array_key_exists('assignee_id', $before) && $after['assignee_id'] !== $before['assignee_id']) {
            $this->handle($task, 'assignee_changed', $after['assignee_id'] ? (string) $after['assignee_id'] : null);
        }

        if (array_key_exists('due_date', $before) && $dueDate($after['due_date']) !== $dueDate($before['due_date'])) {
            $this->handle($task, 'due_date_changed');
        }
    }

    /**
     * When the last open subtask is completed, fire "all subtasks completed" on the parent.
     */
    private function handleParentCompletion(Task $task): void
    {
        $parent = $task->parent_id ? Task::query()->find($task->parent_id) : null;

        if ($parent && ! $parent->subtasks()->where('status', '!=', 'complete')->exists()) {
            $this->handle($parent, 'subtasks_completed');
        }
    }

    private function apply(AutomationRule $rule, Task $task): void
    {
        $value = $rule->action_value;

        match ($rule->action) {
            'mark_complete' => $task->update(['status' => 'complete', 'completed_at' => now()]),
            'mark_incomplete' => $task->update(['status' => 'not_started', 'completed_at' => null]),
            'move_to_section' => $task->project->sections()->whereKey((int) $value)->exists() ? $task->update(['section_id' => (int) $value]) : null,
            'move_to_project' => $this->moveToProject($task, (int) $value),
            'assign_to' => $this->assign($task, (int) $value),
            'unassign' => $task->update(['assignee_id' => null]),
            'set_priority' => in_array($value, ['low', 'medium', 'high', 'urgent'], true) ? $task->update(['priority' => $value]) : null,
            'set_status' => in_array($value, ['not_started', 'in_progress', 'blocked', 'complete'], true) ? $task->update(['status' => $value, 'completed_at' => $value === 'complete' ? now() : null]) : null,
            'set_due_in_days' => is_numeric($value) ? $task->update(['due_date' => today()->addDays((int) $value)]) : null,
            'clear_due_date' => $task->update(['due_date' => null]),
            'add_comment' => $value ? $task->comments()->create(['workspace_id' => $task->workspace_id, 'author_id' => $rule->creator_id, 'body' => $value]) : null,
            'add_subtask' => $value ? $this->addSubtask($task, $rule, $value) : null,
            default => null,
        };
    }

    private function assign(Task $task, int $userId): void
    {
        $isMember = User::query()->whereKey($userId)
            ->whereHas('workspaceMemberships', fn ($query) => $query->where('workspace_id', $task->workspace_id)->where('status', 'active'))
            ->exists();

        if ($isMember) {
            $task->update(['assignee_id' => $userId]);
        }
    }

    /**
     * Move the task, and its subtasks, into another project of the same workspace,
     * placing it in that project's first section.
     */
    private function moveToProject(Task $task, int $projectId): void
    {
        $target = Project::query()->whereKey($projectId)->where('workspace_id', $task->workspace_id)->first();

        if (! $target || $target->id === $task->project_id) {
            return;
        }

        $task->subtasks()->update(['project_id' => $target->id]);
        $task->update([
            'project_id' => $target->id,
            'section_id' => $target->sections()->where('completes_tasks', $task->status === 'complete')->value('id') ?? $target->sections()->value('id'),
            'position' => ((int) $target->tasks()->max('position')) + 1,
        ]);
    }

    private function addSubtask(Task $task, AutomationRule $rule, string $title): void
    {
        $task->subtasks()->create([
            'workspace_id' => $task->workspace_id,
            'project_id' => $task->project_id,
            'creator_id' => $rule->creator_id,
            'title' => mb_substr($title, 0, 250),
            'position' => ((int) $task->subtasks()->max('position')) + 1,
        ]);
    }
}
