<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\RunAutomationRules;
use App\Events\TaskChanged;
use App\Http\Controllers\Controller;
use App\Http\Resources\TaskResource;
use App\Models\Task;
use App\Notifications\ApprovalDecided;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class TaskApprovalController extends Controller
{
    /**
     * Record a decision on an approval task. Approving also completes the task; asking
     * for changes or rejecting keeps it open. The person who requested the approval
     * (the task's creator) is notified.
     */
    public function __invoke(Request $request, Task $task, RunAutomationRules $runAutomationRules): TaskResource
    {
        abort_unless($request->user()->current_workspace_id === $task->workspace_id, 404);
        Gate::authorize('comment', $task->project);
        abort_unless($task->type === 'approval', 422, 'This task is not an approval.');
        abort_unless($task->assignee_id === null || $task->assignee_id === $request->user()->id || Gate::allows('manage', $task->project), 403, 'Only the assigned approver can decide.');

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'changes_requested', 'rejected'])],
            'comment' => ['nullable', 'string', 'max:5000'],
        ]);
        $task->update([
            'approval_status' => $validated['decision'],
            'approval_decided_by' => $request->user()->id,
            'approval_decided_at' => now(),
            'status' => $validated['decision'] === 'approved' ? 'complete' : 'in_progress',
            'completed_at' => $validated['decision'] === 'approved' ? now() : null,
        ]);

        if (! empty($validated['comment'])) {
            $task->comments()->create(['workspace_id' => $task->workspace_id, 'author_id' => $request->user()->id, 'body' => $validated['comment']]);
        }

        $task->activities()->create(['workspace_id' => $task->workspace_id, 'actor_id' => $request->user()->id, 'event' => 'approval.'.$validated['decision']]);

        if ($task->creator_id !== $request->user()->id) {
            $task->creator->notify((new ApprovalDecided($task, $request->user()->name))->afterCommit());
        }

        $runAutomationRules->handle($task, 'approval_decided', $validated['decision']);
        TaskChanged::dispatch($task, 'approval_decided');

        return new TaskResource($task->refresh()->load(['assignee', 'approvalDecider', 'predecessors', 'customFields']));
    }
}
