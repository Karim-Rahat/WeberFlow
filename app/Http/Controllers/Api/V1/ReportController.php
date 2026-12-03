<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SavedReport;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ReportController extends Controller
{
    /** @var list<string> */
    private const GROUPS = ['status', 'priority', 'assignee', 'project', 'type'];

    public function run(Request $request, Workspace $workspace): JsonResponse
    {
        Gate::authorize('view', $workspace);
        $validated = $request->validate($this->reportRules($workspace));

        return response()->json(['data' => $this->buildReport($request->user(), $workspace, $validated['group_by'], $validated['filters'] ?? [])]);
    }

    public function index(Request $request, Workspace $workspace): JsonResponse
    {
        Gate::authorize('view', $workspace);

        return response()->json(['data' => $workspace->savedReports()->where('owner_id', $request->user()->id)->get(['id', 'name', 'group_by', 'filters', 'created_at'])]);
    }

    public function store(Request $request, Workspace $workspace): JsonResponse
    {
        Gate::authorize('view', $workspace);
        $validated = $request->validate(['name' => ['required', 'string', 'max:120'], ...$this->reportRules($workspace)]);
        $report = $workspace->savedReports()->create([...$validated, 'filters' => $validated['filters'] ?? [], 'owner_id' => $request->user()->id]);

        return response()->json(['data' => $report], 201);
    }

    public function show(Request $request, SavedReport $savedReport): JsonResponse
    {
        abort_unless($savedReport->owner_id === $request->user()->id && $request->user()->current_workspace_id === $savedReport->workspace_id, 404);

        return response()->json(['data' => [...$savedReport->only(['id', 'name', 'group_by', 'filters']), 'result' => $this->buildReport($request->user(), $request->user()->currentWorkspace, $savedReport->group_by, $savedReport->filters ?? [])]]);
    }

    public function destroy(Request $request, SavedReport $savedReport): JsonResponse
    {
        abort_unless($savedReport->owner_id === $request->user()->id, 404);
        $savedReport->delete();

        return response()->json(status: 204);
    }

    /** @return array<string, mixed> */
    private function reportRules(Workspace $workspace): array
    {
        return [
            'group_by' => ['required', Rule::in(self::GROUPS)],
            'filters' => ['nullable', 'array'],
            'filters.project_ids' => ['nullable', 'array'],
            'filters.project_ids.*' => ['integer', Rule::exists('projects', 'id')->where('workspace_id', $workspace->id)],
            'filters.assignee_id' => ['nullable', 'integer'],
            'filters.status' => ['nullable', Rule::in(['not_started', 'in_progress', 'blocked', 'complete'])],
            'filters.priority' => ['nullable', Rule::in(['low', 'medium', 'high', 'urgent'])],
            'filters.due_from' => ['nullable', 'date'],
            'filters.due_to' => ['nullable', 'date'],
        ];
    }

    /**
     * Count tasks the user can see, grouped into chart buckets.
     *
     * @param  array<string, mixed>  $filters
     * @return array{group_by: string, total: int, completed: int, overdue: int, buckets: list<array{key: string, label: string, total: int, completed: int, overdue: int}>}
     */
    private function buildReport(User $user, Workspace $workspace, string $groupBy, array $filters): array
    {
        $visibleProjectIds = $workspace->projects()->visibleTo($user, $workspace)->pluck('id');
        $projectIds = empty($filters['project_ids']) ? $visibleProjectIds : $visibleProjectIds->intersect($filters['project_ids']);

        $tasks = Task::query()
            ->whereIn('project_id', $projectIds)
            ->when($filters['assignee_id'] ?? null, fn ($query, $assigneeId) => $query->where('assignee_id', $assigneeId))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['priority'] ?? null, fn ($query, $priority) => $query->where('priority', $priority))
            ->when($filters['due_from'] ?? null, fn ($query, $from) => $query->whereDate('due_date', '>=', $from))
            ->when($filters['due_to'] ?? null, fn ($query, $to) => $query->whereDate('due_date', '<=', $to))
            ->with(['assignee:id,name', 'project:id,name'])
            ->get();

        $isOverdue = fn (Task $task): bool => $task->status !== 'complete' && $task->due_date !== null && $task->due_date->lt(today());
        $buckets = $tasks->groupBy(fn (Task $task): string => match ($groupBy) {
            'assignee' => (string) ($task->assignee_id ?? 0),
            'project' => (string) $task->project_id,
            default => (string) $task->{$groupBy},
        })->map(function ($group, string $key) use ($groupBy, $isOverdue): array {
            $first = $group->first();

            return [
                'key' => $key,
                'label' => match ($groupBy) {
                    'assignee' => $first->assignee?->name ?? 'Unassigned',
                    'project' => $first->project->name,
                    default => ucfirst(str_replace('_', ' ', $key)),
                },
                'total' => $group->count(),
                'completed' => $group->where('status', 'complete')->count(),
                'overdue' => $group->filter($isOverdue)->count(),
            ];
        })->sortByDesc('total')->values()->all();

        return [
            'group_by' => $groupBy,
            'total' => $tasks->count(),
            'completed' => $tasks->where('status', 'complete')->count(),
            'overdue' => $tasks->filter($isOverdue)->count(),
            'buckets' => $buckets,
        ];
    }
}
