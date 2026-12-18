<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Team;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Sharing a project with a whole team: everyone on the team gets the team's role.
 */
class ProjectTeamController extends Controller
{
    public function index(Request $request, Project $project): JsonResponse
    {
        $this->ensureCurrentWorkspace($request, $project);
        Gate::authorize('view', $project);

        return response()->json($this->teams($project));
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->ensureCurrentWorkspace($request, $project);
        Gate::authorize('manage', $project);
        $validated = $request->validate([
            'team_id' => ['required', Rule::exists('teams', 'id')->where('workspace_id', $project->workspace_id)],
            'role' => ['required', Rule::in(['editor', 'commenter', 'viewer'])],
        ]);
        $project->teams()->syncWithoutDetaching([$validated['team_id'] => ['role' => $validated['role']]]);
        $project->teams()->updateExistingPivot($validated['team_id'], ['role' => $validated['role']]);

        return response()->json($this->teams($project), 201);
    }

    public function destroy(Request $request, Project $project, int $teamId): JsonResponse
    {
        $this->ensureCurrentWorkspace($request, $project);
        Gate::authorize('manage', $project);
        $project->teams()->detach($teamId);

        return response()->json(status: 204);
    }

    /**
     * @return array{data: list<array{id: int, name: string, members_count: int, role: string}>, available: list<array{id: int, name: string, members_count: int}>}
     */
    private function teams(Project $project): array
    {
        $shared = $project->teams()->withCount('members')->orderBy('name')->get();
        $available = Team::query()->where('workspace_id', $project->workspace_id)->whereNotIn('id', $shared->modelKeys())->withCount('members')->orderBy('name')->get();

        return [
            'data' => $shared->map(fn (Team $team): array => ['id' => $team->id, 'name' => $team->name, 'members_count' => $team->members_count, 'role' => $team->pivot->role])->all(),
            'available' => $available->map(fn (Team $team): array => ['id' => $team->id, 'name' => $team->name, 'members_count' => $team->members_count])->all(),
        ];
    }

    private function ensureCurrentWorkspace(Request $request, Project $project): void
    {
        abort_unless($request->user()->current_workspace_id === $project->workspace_id, 404);
    }
}
