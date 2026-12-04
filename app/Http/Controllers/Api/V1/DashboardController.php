<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Goal;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    /**
     * The signed-in person's home page for their current workspace: their own tasks
     * (upcoming, overdue and recently completed), recent projects, how teammates are
     * doing, tasks they handed to others, and goals. Only visible projects count.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $request->validate(['period' => ['nullable', 'in:week,month']]);

        $user = $request->user();
        $workspace = $user->currentWorkspace;
        abort_unless($workspace !== null, 404);

        $period = $request->input('period', 'week');
        $periodStart = $period === 'month' ? today()->startOfMonth() : today()->startOfWeek();
        $visibleProjectIds = $workspace->projects()->visibleTo($user, $workspace)->pluck('id');

        $visibleTasks = fn (): Builder => Task::query()->whereIn('project_id', $visibleProjectIds);
        $myOpenTasks = fn (): Builder => $visibleTasks()->where('assignee_id', $user->id)->where('status', '!=', 'complete');

        $upcoming = $myOpenTasks()
            ->where(fn (Builder $query) => $query->whereNull('due_date')->orWhereDate('due_date', '>=', today()))
            ->orderByRaw('due_date is null')
            ->orderBy('due_date');
        $overdue = $myOpenTasks()->whereDate('due_date', '<', today())->orderByDesc('due_date');
        $completed = $visibleTasks()->where('assignee_id', $user->id)->where('status', 'complete')->latest('completed_at');

        $myProjectIds = Project::query()
            ->whereIn('id', $visibleProjectIds)
            ->where(fn (Builder $query) => $query->where('owner_id', $user->id)->orWhereHas('members', fn (Builder $members) => $members->whereKey($user->id)))
            ->pluck('id');

        return response()->json(['data' => [
            'period' => $period,
            'summary' => [
                'completed' => $visibleTasks()->where('assignee_id', $user->id)->where('status', 'complete')->where('completed_at', '>=', $periodStart)->count(),
                'collaborators' => $this->collaboratorCount($myProjectIds, $user),
            ],
            'metrics' => [
                'due_today' => $myOpenTasks()->whereDate('due_date', today())->count(),
                'overdue' => $myOpenTasks()->whereDate('due_date', '<', today())->count(),
                'completed_this_week' => $visibleTasks()->where('assignee_id', $user->id)->where('status', 'complete')->where('completed_at', '>=', today()->startOfWeek())->count(),
                'active_projects' => Project::query()->whereIn('id', $visibleProjectIds)->where('status', '!=', 'complete')->count(),
                'pending_approvals' => $myOpenTasks()->where('type', 'approval')->where('approval_status', 'pending')->count(),
                'minutes_this_week' => (int) $user->timeEntries()->where('workspace_id', $workspace->id)->whereNull('started_at')->where('entry_date', '>=', today()->startOfWeek())->sum('minutes'),
            ],
            'my_tasks' => $this->taskRows($myOpenTasks()->orderByRaw('due_date is null')->orderBy('due_date')->limit(12)->get()),
            'task_tabs' => [
                'upcoming' => $this->taskRows($upcoming->limit(25)->get()),
                'overdue' => $this->taskRows($overdue->limit(25)->get()),
                'completed' => $this->taskRows($completed->limit(25)->get()),
            ],
            'projects' => Project::query()
                ->whereIn('id', $visibleProjectIds)
                ->where('status', '!=', 'complete')
                ->latest('updated_at')
                ->limit(12)
                ->get()
                ->map(fn (Project $project): array => ['id' => $project->id, 'name' => $project->name, 'status' => $project->status, 'progress' => $project->progress(), 'due_date' => $project->due_date?->toDateString()]),
            'people' => $this->people($workspace->members()->orderBy('name')->limit(12)->get(), $visibleProjectIds, $periodStart),
            'assigned_by_me' => $this->taskRows($visibleTasks()
                ->where('creator_id', $user->id)
                ->whereNotNull('assignee_id')
                ->where('assignee_id', '!=', $user->id)
                ->where('status', '!=', 'complete')
                ->orderByRaw('due_date is null')
                ->orderBy('due_date')
                ->limit(12)
                ->get()),
            'goals' => $workspace->goals()->with('projects')->whereNull('parent_id')->where('status', '!=', 'complete')->limit(4)->get()->map(fn (Goal $goal): array => ['id' => $goal->id, 'title' => $goal->title, 'status' => $goal->status, 'progress' => $goal->progress()]),
        ]]);
    }

    /**
     * @param  Collection<int, Task>  $tasks
     * @return Collection<int, array{id: int, title: string, status: string, priority: string, type: string, due_date: string|null, completed_at: string|null, project: array{id: int, name: string}, assignee: array{id: int, name: string}|null}>
     */
    private function taskRows(Collection $tasks): Collection
    {
        $tasks->loadMissing(['project:id,name', 'assignee:id,name']);

        return $tasks->map(fn (Task $task): array => [
            'id' => $task->id,
            'title' => $task->title,
            'status' => $task->status,
            'priority' => $task->priority,
            'type' => $task->type,
            'due_date' => $task->due_date?->toDateString(),
            'completed_at' => $task->completed_at?->toIso8601String(),
            'project' => ['id' => $task->project->id, 'name' => $task->project->name],
            'assignee' => $task->assignee ? ['id' => $task->assignee->id, 'name' => $task->assignee->name] : null,
        ])->values();
    }

    /**
     * People who share a project with the user: other project members and owners.
     *
     * @param  Collection<int, int>  $projectIds
     */
    private function collaboratorCount(Collection $projectIds, User $user): int
    {
        $members = DB::table('project_members')->whereIn('project_id', $projectIds)->pluck('user_id');
        $owners = Project::query()->whereIn('id', $projectIds)->pluck('owner_id');

        return $members->merge($owners)->unique()->reject(fn (int $id): bool => $id === $user->id)->count();
    }

    /**
     * Each person's overdue, completed-this-period and upcoming task counts.
     *
     * @param  Collection<int, User>  $members
     * @param  Collection<int, int>  $projectIds
     * @return Collection<int, array{id: int, name: string, overdue: int, completed: int, upcoming: int}>
     */
    private function people(Collection $members, Collection $projectIds, Carbon $periodStart): Collection
    {
        $today = today()->toDateString();
        $counts = Task::query()
            ->whereIn('project_id', $projectIds)
            ->whereIn('assignee_id', $members->modelKeys())
            ->groupBy('assignee_id')
            ->selectRaw('assignee_id')
            ->selectRaw("SUM(CASE WHEN status != 'complete' AND due_date < ? THEN 1 ELSE 0 END) AS overdue", [$today])
            ->selectRaw("SUM(CASE WHEN status = 'complete' AND completed_at >= ? THEN 1 ELSE 0 END) AS completed", [$periodStart])
            ->selectRaw("SUM(CASE WHEN status != 'complete' AND (due_date IS NULL OR due_date >= ?) THEN 1 ELSE 0 END) AS upcoming", [$today])
            ->get()
            ->keyBy('assignee_id');

        return $members->map(fn (User $member): array => [
            'id' => $member->id,
            'name' => $member->name,
            'overdue' => (int) ($counts[$member->id]->overdue ?? 0),
            'completed' => (int) ($counts[$member->id]->completed ?? 0),
            'upcoming' => (int) ($counts[$member->id]->upcoming ?? 0),
        ])->values();
    }
}
