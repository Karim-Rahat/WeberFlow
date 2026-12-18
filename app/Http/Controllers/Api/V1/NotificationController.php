<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Task;
use App\Notifications\ApprovalDecided;
use App\Notifications\TaskAssigned;
use App\Notifications\TaskCommented;
use App\Notifications\TaskDueSoon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;

class NotificationController extends Controller
{
    /**
     * The person's latest notifications, each with the task it is about and the address that opens it.
     */
    public function index(Request $request): JsonResponse
    {
        $notifications = $request->user()->notifications()->latest()->limit(50)->get();
        $tasks = $this->visibleTasks($request, $notifications);

        return response()->json([
            'data' => $notifications->map(fn (DatabaseNotification $notification): array => $this->present($notification, $tasks->get($notification->data['task_id'] ?? null))),
            'unread_count' => $request->user()->unreadNotifications()->count(),
        ]);
    }

    public function read(Request $request, string $notification): JsonResponse
    {
        $item = $request->user()->notifications()->findOrFail($notification);
        $item->markAsRead();

        return response()->json(['data' => $item->fresh()]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(status: 204);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(DatabaseNotification $notification, ?Task $task): array
    {
        return [
            'id' => $notification->id,
            'kind' => $this->kind($notification),
            'data' => $notification->data,
            'read_at' => $notification->read_at,
            'created_at' => $notification->created_at,
            'task' => $task ? [
                'id' => $task->id,
                'title' => $task->title,
                'project' => $task->project->name,
                'url' => $task->appUrl(),
            ] : null,
        ];
    }

    private function kind(DatabaseNotification $notification): string
    {
        return match ($notification->type) {
            TaskAssigned::class => 'assigned',
            TaskDueSoon::class => 'due',
            ApprovalDecided::class => 'approval',
            TaskCommented::class => ($notification->data['mentioned'] ?? false) ? 'mention' : 'comment',
            default => 'update',
        };
    }

    /**
     * The tasks the notifications point at, leaving out any the person can no longer open.
     *
     * @param  Collection<int, DatabaseNotification>  $notifications
     * @return Collection<int, Task>
     */
    private function visibleTasks(Request $request, Collection $notifications): Collection
    {
        $ids = $notifications->pluck('data.task_id')->filter()->unique();

        return Task::query()->whereIn('id', $ids)->with('project.workspace')->get()
            ->filter(fn (Task $task): bool => $task->project !== null && $request->user()->can('view', $task->project))
            ->each(fn (Task $task) => $task->setRelation('workspace', $task->project->workspace))
            ->keyBy('id');
    }
}
