<?php

namespace App\Actions;

use App\Models\ProjectSection;
use App\Models\Task;

/**
 * Keep a task's section and completion in step, the way a "Done" section behaves:
 * completing a task moves it into the project's done section, moving a task into
 * that section completes it, and reopening a task there moves it back out.
 * Only top-level tasks live in sections, so subtasks are left alone.
 */
class SyncTaskCompletionSection
{
    /**
     * @param  array{status?: string|null, section_id?: int|null}  $before
     */
    public function handle(Task $task, array $before): void
    {
        if ($task->parent_id !== null) {
            return;
        }

        $wasComplete = ($before['status'] ?? null) === 'complete';
        $isComplete = $task->status === 'complete';
        $sectionChanged = $task->section_id !== ($before['section_id'] ?? null);
        $section = $task->section_id ? ProjectSection::query()->find($task->section_id) : null;

        if ($sectionChanged && $section?->completes_tasks && ! $isComplete) {
            $task->update(['status' => 'complete', 'completed_at' => now()]);

            return;
        }

        if ($isComplete && ! $wasComplete && ! $section?->completes_tasks) {
            $doneSection = $task->project->sections()->where('completes_tasks', true)->first();

            if ($doneSection) {
                $task->update(['section_id' => $doneSection->id]);
            }

            return;
        }

        if ($wasComplete && ! $isComplete && $section?->completes_tasks && ! $sectionChanged) {
            $openSection = $task->project->sections()->where('completes_tasks', false)->first();
            $task->update(['section_id' => $openSection?->id]);
        }
    }
}
