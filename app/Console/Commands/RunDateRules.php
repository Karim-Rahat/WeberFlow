<?php

namespace App\Console\Commands;

use App\Actions\RunAutomationRules;
use App\Models\AutomationRule;
use App\Models\Task;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tasks:run-date-rules')]
#[Description('Run "due date approaching" and "task overdue" rules for open tasks; schedule once a day')]
class RunDateRules extends Command
{
    public function handle(RunAutomationRules $runAutomationRules): int
    {
        $runs = 0;
        $rules = AutomationRule::query()->where('is_active', true)->whereIn('trigger', ['due_soon', 'task_overdue'])->get();

        foreach ($rules->groupBy('project_id') as $projectId => $projectRules) {
            if ($projectRules->contains('trigger', 'task_overdue')) {
                // A task becomes overdue the day after its due date; running once that day keeps the rule from repeating.
                $runs += $this->runFor($runAutomationRules, (int) $projectId, today()->subDay()->toDateString(), 'task_overdue', null);
            }

            $projectRules->where('trigger', 'due_soon')
                ->map(fn (AutomationRule $rule): int => max(0, (int) ($rule->trigger_value ?: 1)))
                ->unique()
                ->each(function (int $days) use (&$runs, $runAutomationRules, $projectId): void {
                    $runs += $this->runFor($runAutomationRules, (int) $projectId, today()->addDays($days)->toDateString(), 'due_soon', (string) $days);
                });
        }

        $this->info("Ran {$runs} rule(s).");

        return self::SUCCESS;
    }

    private function runFor(RunAutomationRules $runAutomationRules, int $projectId, string $dueDate, string $trigger, ?string $value): int
    {
        $runs = 0;

        Task::query()
            ->where('project_id', $projectId)
            ->where('status', '!=', 'complete')
            ->whereDate('due_date', $dueDate)
            ->chunkById(200, function ($tasks) use (&$runs, $runAutomationRules, $trigger, $value): void {
                foreach ($tasks as $task) {
                    $runs += $runAutomationRules->handle($task, $trigger, $value);
                }
            });

        return $runs;
    }
}
