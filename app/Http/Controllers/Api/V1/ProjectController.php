<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreProjectRequest;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ProjectController extends Controller
{
    public function index(Request $request, Workspace $workspace): AnonymousResourceCollection
    {
        $this->ensureWorkspaceMember($request, $workspace);

        return ProjectResource::collection(
            $workspace->projects()->visibleTo($request->user(), $workspace)->withCount('tasks')->latest()->get(),
        );
    }

    public function store(StoreProjectRequest $request, Workspace $workspace): ProjectResource
    {
        $this->ensureWorkspaceMember($request, $workspace);
        Gate::authorize('create', [Project::class, $workspace->id]);

        $project = $workspace->projects()->create([
            ...$request->safe()->only(['name', 'description', 'start_date', 'due_date', 'team_id', 'privacy']),
            'status' => $request->validated('status', 'on_track') ?? 'on_track',
            'owner_id' => $request->user()->id,
        ]);

        $project->sections()->create(['name' => 'General', 'position' => 0]);

        return new ProjectResource($project->loadCount('tasks'));
    }

    public function show(Request $request, Project $project): ProjectResource
    {
        $this->ensureCurrentWorkspace($request, $project);
        Gate::authorize('view', $project);

        return new ProjectResource($project->load([
            'tasks' => fn ($query) => $query->with(['assignee', 'predecessors.assignee', 'customFields']),
            'customFields',
            'forms',
            'members',
            'statusUpdates',
            'sections',
        ])->loadCount('tasks'));
    }

    public function update(Request $request, Project $project): ProjectResource
    {
        $this->ensureCurrentWorkspace($request, $project);
        Gate::authorize('manage', $project);
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:5000'],
            'status' => ['sometimes', Rule::in(['on_track', 'at_risk', 'off_track', 'complete'])],
            'privacy' => ['sometimes', Rule::in(['workspace', 'private'])],
            'team_id' => ['nullable', Rule::exists('teams', 'id')->where('workspace_id', $project->workspace_id)],
            'start_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
        ]);
        $project->update($validated);

        return new ProjectResource($project->load(['members', 'statusUpdates'])->loadCount('tasks'));
    }

    public function workload(Request $request, Project $project): JsonResponse
    {
        $this->ensureCurrentWorkspace($request, $project);
        Gate::authorize('view', $project);

        $rows = $project->tasks()
            ->reorder()
            ->selectRaw("assignee_id, count(*) as total, sum(case when status = 'complete' then 1 else 0 end) as completed, sum(case when status = 'blocked' then 1 else 0 end) as blocked")
            ->with('assignee:id,name')
            ->groupBy('assignee_id')
            ->get()
            ->map(fn ($row): array => [
                'assignee' => $row->assignee ? ['id' => $row->assignee->id, 'name' => $row->assignee->name] : null,
                'total' => (int) $row->total,
                'completed' => (int) $row->completed,
                'blocked' => (int) $row->blocked,
            ]);

        return response()->json(['data' => $rows]);
    }

    private function ensureWorkspaceMember(Request $request, Workspace $workspace): void
    {
        abort_unless($request->user()->workspaces()->whereKey($workspace->getKey())->exists(), 404);
    }

    private function ensureCurrentWorkspace(Request $request, Project $project): void
    {
        abort_unless($request->user()->current_workspace_id === $project->workspace_id, 404);
    }
}
