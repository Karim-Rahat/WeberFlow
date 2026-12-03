<?php

namespace App\Console\Commands;

use App\Models\Task;
use App\Notifications\TaskDueSoon;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tasks:send-due-reminders')]
#[Description('Queue one reminder for each open, assigned task due today or tomorrow')]
class SendDueTaskReminders extends Command
{
    public function handle(): int
    {
        $count = 0;

        Task::query()
            ->with('assignee.notificationPreference')
            ->whereNotNull('assignee_id')
            ->where('status', '!=', 'complete')
            ->whereNull('due_reminder_sent_at')
            ->whereBetween('due_date', [today()->toDateString(), today()->addDay()->toDateString()])
            ->chunkById(200, function ($tasks) use (&$count): void {
                foreach ($tasks as $task) {
                    $task->assignee->notify(new TaskDueSoon($task));
                    $task->forceFill(['due_reminder_sent_at' => now()])->save();
                    $count++;
                }
            });

        $this->info("Queued {$count} reminder(s).");

        return self::SUCCESS;
    }
}
