<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Goal;
use App\Models\Project;
use App\Models\Task;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    /**
     * The signed-in person's home page for their current workspace: their own task
     * counts and list, plus the projects and goals they can see.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        $workspace = $user->currentWorkspace;
        abort_unless($workspace !== null, 404);

        $visibleProjectIds = $workspace->projects()->visibleTo($user, $workspace)->pluck('id');
        $myOpenTasks = Task::query()
            ->whereIn('project_id', $visibleProjectIds)
            ->where('assignee_id', $user->id)
            ->where('status', '!=', 'complete');

        $myTasks = (clone $myOpenTasks)
            ->with('project:id,name')
            ->orderByRaw('due_date is null')
            ->orderBy('due_date')
            ->limit(12)
            ->get()
            ->map(fn (Task $task): array => ['id' => $task->id, 'title' => $task->title, 'status' => $task->status, 'priority' => $task->priority, 'type' => $task->type, 'due_date' => $task->due_date?->toDateString(), 'project' => ['id' => $task->project->id, 'name' => $task->project->name]]);

        $projects = Project::query()->whereIn('id', $visibleProjectIds)->where('status', '!=', 'complete')->latest('updated_at')->limit(6)->get();

        return response()->json(['data' => [
            'metrics' => [
                'due_today' => (clone $myOpenTasks)->whereDate('due_date', today())->count(),
                'overdue' => (clone $myOpenTasks)->whereDate('due_date', '<', today())->count(),
                'completed_this_week' => Task::query()->whereIn('project_id', $visibleProjectIds)->where('assignee_id', $user->id)->where('status', 'complete')->where('completed_at', '>=', today()->startOfWeek())->count(),
                'active_projects' => Project::query()->whereIn('id', $visibleProjectIds)->where('status', '!=', 'complete')->count(),
                'pending_approvals' => (clone $myOpenTasks)->where('type', 'approval')->where('approval_status', 'pending')->count(),
                'minutes_this_week' => (int) $user->timeEntries()->where('workspace_id', $workspace->id)->whereNull('started_at')->where('entry_date', '>=', today()->startOfWeek())->sum('minutes'),
            ],
            'my_tasks' => $myTasks,
            'projects' => $projects->map(fn (Project $project): array => ['id' => $project->id, 'name' => $project->name, 'status' => $project->status, 'progress' => $project->progress(), 'due_date' => $project->due_date?->toDateString()]),
            'goals' => $workspace->goals()->with('projects')->whereNull('parent_id')->where('status', '!=', 'complete')->limit(4)->get()->map(fn (Goal $goal): array => ['id' => $goal->id, 'title' => $goal->title, 'status' => $goal->status, 'progress' => $goal->progress()]),
        ]]);
    }
}
