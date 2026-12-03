<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ProjectMemberController extends Controller
{
    public function index(Request $request, Project $project): JsonResponse
    {
        $this->ensureCurrentWorkspace($request, $project);
        Gate::authorize('view', $project);

        return response()->json(['data' => $this->members($project)]);
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->ensureCurrentWorkspace($request, $project);
        Gate::authorize('manage', $project);
        $validated = $request->validate([
            'user_id' => ['required', Rule::exists('workspace_members', 'user_id')->where('workspace_id', $project->workspace_id)->where('status', 'active')],
            'role' => ['required', Rule::in(['editor', 'commenter', 'viewer'])],
        ]);
        $project->members()->syncWithoutDetaching([$validated['user_id'] => ['role' => $validated['role']]]);
        $project->members()->updateExistingPivot($validated['user_id'], ['role' => $validated['role']]);

        return response()->json(['data' => $this->members($project)], 201);
    }

    public function destroy(Request $request, Project $project, int $userId): JsonResponse
    {
        $this->ensureCurrentWorkspace($request, $project);
        Gate::authorize('manage', $project);
        $project->members()->detach($userId);

        return response()->json(status: 204);
    }

    /** @return list<array{id: int, name: string, email: string, role: string}> */
    private function members(Project $project): array
    {
        return $project->members()->orderBy('name')->get()
            ->map(fn ($member): array => ['id' => $member->id, 'name' => $member->name, 'email' => $member->email, 'role' => $member->pivot->role])
            ->all();
    }

    private function ensureCurrentWorkspace(Request $request, Project $project): void
    {
        abort_unless($request->user()->current_workspace_id === $project->workspace_id, 404);
    }
}
