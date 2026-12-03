<?php

namespace App\Actions;

use App\Models\AutomationRule;
use App\Models\Task;
use App\Models\User;

class RunAutomationRules
{
    /**
     * Rules only run for changes made by people, never for changes made by other
     * rules, so one rule cannot set off a chain of rules.
     */
    private static bool $running = false;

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
                $this->apply($rule, $task);
                $rule->forceFill(['run_count' => $rule->run_count + 1, 'last_run_at' => now()])->save();
                $task->activities()->create(['workspace_id' => $task->workspace_id, 'actor_id' => null, 'event' => 'rule.applied', 'metadata' => ['rule_id' => $rule->id, 'name' => $rule->name]]);
            }
        } finally {
            self::$running = false;
        }

        return $rules->count();
    }

    private function apply(AutomationRule $rule, Task $task): void
    {
        $value = $rule->action_value;

        match ($rule->action) {
            'assign_to' => $this->assign($task, (int) $value),
            'set_priority' => in_array($value, ['low', 'medium', 'high', 'urgent'], true) ? $task->update(['priority' => $value]) : null,
            'set_status' => in_array($value, ['not_started', 'in_progress', 'blocked', 'complete'], true) ? $task->update(['status' => $value, 'completed_at' => $value === 'complete' ? now() : null]) : null,
            'move_to_section' => $task->project->sections()->whereKey((int) $value)->exists() ? $task->update(['section_id' => (int) $value]) : null,
            'add_comment' => $value ? $task->comments()->create(['workspace_id' => $task->workspace_id, 'author_id' => $rule->creator_id, 'body' => $value]) : null,
            'set_due_in_days' => is_numeric($value) ? $task->update(['due_date' => today()->addDays((int) $value)]) : null,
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
}
