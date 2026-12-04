<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\RunAutomationRules;
use App\Actions\SyncTaskCompletionSection;
use App\Events\TaskChanged;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTaskRequest;
use App\Http\Resources\TaskResource;
use App\Models\Project;
use App\Notifications\TaskAssigned;
use Illuminate\Support\Facades\Gate;

class ProjectTaskController extends Controller
{
    public function store(StoreTaskRequest $request, Project $project, RunAutomationRules $runAutomationRules, SyncTaskCompletionSection $syncTaskCompletionSection): TaskResource
    {
        abort_unless($request->user()->current_workspace_id === $project->workspace_id, 404);
        Gate::authorize('update', $project);

        $fields = $request->safe()->only(['section_id', 'parent_id', 'assignee_id', 'title', 'description', 'status', 'priority', 'start_date', 'due_date', 'estimated_minutes', 'is_milestone', 'recurrence', 'recurrence_interval']);

        // A new top-level task without a section goes into the project's first open section, not outside all of them.
        if (empty($fields['section_id']) && empty($fields['parent_id'])) {
            $fields['section_id'] = $project->sections()->reorder()->orderBy('completes_tasks')->orderBy('position')->value('id');
        }

        $task = $project->tasks()->create([
            ...$fields,
            'type' => $request->validated('type') ?? 'task',
            'approval_status' => $request->validated('type') === 'approval' ? 'pending' : null,
            'workspace_id' => $project->workspace_id,
            'creator_id' => $request->user()->id,
            'position' => ((int) $project->tasks()->max('position')) + 1,
        ]);

        $customFields = collect($request->validated('custom_fields', []))
            ->only($project->customFields()->pluck('id')->map(fn (int $id): string => (string) $id)->all())
            ->map(fn (?string $value): array => ['value' => $value]);
        $task->customFields()->sync($customFields);

        $task->activities()->create(['workspace_id' => $project->workspace_id, 'actor_id' => $request->user()->id, 'event' => 'task.created']);
        $syncTaskCompletionSection->handle($task, ['status' => 'not_started', 'section_id' => null]);
        $runAutomationRules->handle($task, 'task_created');
        $task->refresh();

        if ($task->assignee_id && $task->assignee_id !== $request->user()->id) {
            $task->assignee->notify((new TaskAssigned($task))->afterCommit());
        }

        TaskChanged::dispatch($task, 'created');

        return new TaskResource($task->load(['assignee', 'predecessors', 'customFields']));
    }
}
