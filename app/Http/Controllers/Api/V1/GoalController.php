<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\WorkspaceUpdated;
use App\Http\Controllers\Controller;
use App\Models\Goal;
use App\Models\Project;
use App\Models\Workspace;
use App\WorkspaceRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class GoalController extends Controller
{
    public function index(Request $request, Workspace $workspace): JsonResponse
    {
        Gate::authorize('view', $workspace);
        $goals = $workspace->goals()->with(['owner:id,name', 'team:id,name', 'projects', 'statusUpdates'])->orderBy('due_date')->orderBy('id')->get();

        return response()->json(['data' => $goals->map(fn (Goal $goal): array => $this->goalData($request, $goal))]);
    }

    public function store(Request $request, Workspace $workspace): JsonResponse
    {
        abort_unless($request->user()->hasWorkspaceRole($workspace, WorkspaceRole::Owner, WorkspaceRole::Admin, WorkspaceRole::Member), 403);
        $validated = $request->validate($this->rules($workspace, true));
        $goal = $workspace->goals()->create([
            ...collect($validated)->except('project_ids')->all(),
            'owner_id' => $validated['owner_id'] ?? $request->user()->id,
            'metric' => $validated['metric'] ?? 'projects',
        ]);
        $goal->projects()->sync($validated['project_ids'] ?? []);
        WorkspaceUpdated::dispatch($workspace->id, 'goals', $goal->id, 'created');

        return response()->json(['data' => $this->goalData($request, $goal->load(['owner:id,name', 'team:id,name', 'projects', 'statusUpdates']))], 201);
    }

    public function update(Request $request, Goal $goal): JsonResponse
    {
        $this->ensureCurrentWorkspace($request, $goal);
        $this->authorizeEdit($request, $goal);
        $validated = $request->validate($this->rules($goal->workspace, false, $goal));
        $goal->update(collect($validated)->except('project_ids')->all());

        if (array_key_exists('project_ids', $validated)) {
            $goal->projects()->sync($validated['project_ids']);
        }

        WorkspaceUpdated::dispatch($goal->workspace_id, 'goals', $goal->id, 'updated');

        return response()->json(['data' => $this->goalData($request, $goal->load(['owner:id,name', 'team:id,name', 'projects', 'statusUpdates']))]);
    }

    public function destroy(Request $request, Goal $goal): JsonResponse
    {
        $this->ensureCurrentWorkspace($request, $goal);
        $this->authorizeEdit($request, $goal);
        $goal->delete();
        WorkspaceUpdated::dispatch($goal->workspace_id, 'goals', $goal->id, 'deleted');

        return response()->json(status: 204);
    }

    /** @return array<string, mixed> */
    private function rules(Workspace $workspace, bool $creating, ?Goal $goal = null): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'title' => [$required, 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:5000'],
            'period' => ['nullable', 'string', 'max:40'],
            'due_date' => ['nullable', 'date'],
            'owner_id' => ['nullable', Rule::exists('workspace_members', 'user_id')->where('workspace_id', $workspace->id)->where('status', 'active')],
            'team_id' => ['nullable', Rule::exists('teams', 'id')->where('workspace_id', $workspace->id)],
            'parent_id' => ['nullable', Rule::exists('goals', 'id')->where('workspace_id', $workspace->id), ...($goal ? [Rule::notIn([$goal->id])] : [])],
            'metric' => ['nullable', Rule::in(['projects', 'subgoals', 'number', 'percent', 'currency'])],
            'start_value' => ['nullable', 'numeric'],
            'target_value' => ['nullable', 'numeric'],
            'current_value' => ['nullable', 'numeric'],
            'status' => ['nullable', Rule::in(['on_track', 'at_risk', 'off_track', 'complete'])],
            'project_ids' => ['sometimes', 'array'],
            'project_ids.*' => ['integer', Rule::exists('projects', 'id')->where('workspace_id', $workspace->id)],
        ];
    }

    /** @return array<string, mixed> */
    private function goalData(Request $request, Goal $goal): array
    {
        $latest = $goal->statusUpdates->first();

        return [
            'id' => $goal->id,
            'title' => $goal->title,
            'description' => $goal->description,
            'period' => $goal->period,
            'due_date' => $goal->due_date?->toDateString(),
            'parent_id' => $goal->parent_id,
            'owner' => ['id' => $goal->owner->id, 'name' => $goal->owner->name],
            'team' => $goal->team ? ['id' => $goal->team->id, 'name' => $goal->team->name] : null,
            'metric' => $goal->metric,
            'start_value' => $goal->start_value,
            'target_value' => $goal->target_value,
            'current_value' => $goal->current_value,
            'status' => $goal->status,
            'progress' => $goal->progress(),
            'can_edit' => $goal->owner_id === $request->user()->id || $request->user()->can('update', $goal->workspace),
            'latest_status' => $latest ? ['status' => $latest->status, 'title' => $latest->title, 'created_at' => $latest->created_at->toISOString()] : null,
            'projects' => $goal->projects->filter(fn (Project $project): bool => $request->user()->can('view', $project))->map(fn (Project $project): array => ['id' => $project->id, 'name' => $project->name, 'progress' => $project->progress()])->values(),
        ];
    }

    private function authorizeEdit(Request $request, Goal $goal): void
    {
        abort_unless($goal->owner_id === $request->user()->id || Gate::allows('update', $goal->workspace), 403);
    }

    private function ensureCurrentWorkspace(Request $request, Goal $goal): void
    {
        abort_unless($request->user()->current_workspace_id === $goal->workspace_id, 404);
    }
}
