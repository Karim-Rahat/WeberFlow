<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\TaskChanged;
use App\Http\Controllers\Controller;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class TimeEntryController extends Controller
{
    public function store(Request $request, Task $task): JsonResponse
    {
        $this->authorizeTask($request, $task);
        $validated = $request->validate([
            'minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'entry_date' => ['nullable', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $entry = $task->timeEntries()->create([...$validated, 'entry_date' => $validated['entry_date'] ?? today(), 'workspace_id' => $task->workspace_id, 'user_id' => $request->user()->id]);
        TaskChanged::dispatch($task, 'time_logged');

        return response()->json(['data' => $this->entryData($entry->load('user:id,name'))], 201);
    }

    /**
     * Start a timer on the task. A person runs one timer at a time, so any timer
     * already running elsewhere is stopped and saved first.
     */
    public function start(Request $request, Task $task): JsonResponse
    {
        $this->authorizeTask($request, $task);
        $this->stopRunningTimer($request);
        $entry = $task->timeEntries()->create(['workspace_id' => $task->workspace_id, 'user_id' => $request->user()->id, 'minutes' => 0, 'entry_date' => today(), 'started_at' => now()]);

        return response()->json(['data' => $this->entryData($entry->load('user:id,name'))], 201);
    }

    public function stop(Request $request): JsonResponse
    {
        $entry = $this->stopRunningTimer($request);
        abort_unless($entry !== null, 404, 'No timer is running.');
        TaskChanged::dispatch($entry->task, 'time_logged');

        return response()->json(['data' => $this->entryData($entry->load('user:id,name'))]);
    }

    public function running(Request $request): JsonResponse
    {
        $entry = $request->user()->timeEntries()->whereNotNull('started_at')->with(['user:id,name', 'task:id,title,project_id'])->first();

        return response()->json(['data' => $entry ? [...$this->entryData($entry), 'task' => ['id' => $entry->task->id, 'title' => $entry->task->title, 'project_id' => $entry->task->project_id]] : null]);
    }

    public function destroy(Request $request, TimeEntry $timeEntry): JsonResponse
    {
        abort_unless($request->user()->current_workspace_id === $timeEntry->workspace_id, 404);
        abort_unless($timeEntry->user_id === $request->user()->id || Gate::allows('manage', $timeEntry->task->project), 403);
        $timeEntry->delete();

        return response()->json(status: 204);
    }

    /**
     * Minutes logged per person and per project over a date range.
     */
    public function timesheet(Request $request, Workspace $workspace): JsonResponse
    {
        Gate::authorize('view', $workspace);
        $validated = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']]);
        $from = $validated['from'] ?? today()->startOfWeek()->toDateString();
        $to = $validated['to'] ?? today()->endOfWeek()->toDateString();
        $visibleProjectIds = $workspace->projects()->visibleTo($request->user(), $workspace)->pluck('id');
        $entries = TimeEntry::query()
            ->where('time_entries.workspace_id', $workspace->id)
            ->whereNull('started_at')
            ->whereBetween('entry_date', [$from, $to])
            ->whereHas('task', fn ($query) => $query->whereIn('project_id', $visibleProjectIds))
            ->with(['user:id,name', 'task:id,title,project_id', 'task.project:id,name'])
            ->get();

        return response()->json(['data' => [
            'from' => $from,
            'to' => $to,
            'total_minutes' => (int) $entries->sum('minutes'),
            'by_person' => $entries->groupBy('user_id')->map(fn ($group): array => ['user' => ['id' => $group->first()->user->id, 'name' => $group->first()->user->name], 'minutes' => (int) $group->sum('minutes')])->values(),
            'by_project' => $entries->groupBy('task.project_id')->map(fn ($group): array => ['project' => ['id' => $group->first()->task->project->id, 'name' => $group->first()->task->project->name], 'minutes' => (int) $group->sum('minutes')])->values(),
        ]]);
    }

    private function stopRunningTimer(Request $request): ?TimeEntry
    {
        $entry = $request->user()->timeEntries()->whereNotNull('started_at')->first();

        if ($entry === null) {
            return null;
        }

        $entry->update(['minutes' => max(1, (int) round($entry->started_at->diffInSeconds(now()) / 60)), 'started_at' => null]);

        return $entry;
    }

    private function authorizeTask(Request $request, Task $task): void
    {
        abort_unless($request->user()->current_workspace_id === $task->workspace_id, 404);
        Gate::authorize('update', $task->project);
    }

    /** @return array<string, mixed> */
    private function entryData(TimeEntry $entry): array
    {
        return ['id' => $entry->id, 'task_id' => $entry->task_id, 'minutes' => $entry->minutes, 'entry_date' => $entry->entry_date->toDateString(), 'started_at' => $entry->started_at?->toISOString(), 'note' => $entry->note, 'user' => ['id' => $entry->user->id, 'name' => $entry->user->name]];
    }
}
