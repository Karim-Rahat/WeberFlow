<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Team;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class TeamController extends Controller
{
    public function index(Request $request, Workspace $workspace): JsonResponse
    {
        Gate::authorize('view', $workspace);

        return response()->json(['data' => $workspace->teams()->with('members:id,name,email,avatar_path')->withCount('projects')->get()->map(fn (Team $team): array => $this->teamData($team))]);
    }

    /**
     * One team with its people and the projects this person can open.
     */
    public function show(Request $request, Team $team): JsonResponse
    {
        Gate::authorize('view', $team->workspace);
        $team->load('members:id,name,email,avatar_path')->loadCount('projects');
        $projects = $team->projects()->orderBy('name')->get(['id', 'workspace_id', 'owner_id', 'name', 'status', 'privacy'])
            ->each(fn (Project $project) => $project->setRelation('workspace', $team->workspace))
            ->filter(fn (Project $project): bool => $request->user()->can('view', $project))
            ->map(fn (Project $project): array => ['id' => $project->id, 'name' => $project->name, 'status' => $project->status])
            ->values();

        return response()->json(['data' => [...$this->teamData($team), 'projects' => $projects]]);
    }

    public function store(Request $request, Workspace $workspace): JsonResponse
    {
        Gate::authorize('update', $workspace);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('teams')->where('workspace_id', $workspace->id)],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);
        $team = $workspace->teams()->create($validated);
        $team->members()->attach($request->user()->id, ['role' => 'lead']);

        return response()->json(['data' => $this->teamData($team->load('members:id,name,email,avatar_path')->loadCount('projects'))], 201);
    }

    public function update(Request $request, Team $team): JsonResponse
    {
        Gate::authorize('update', $team->workspace);
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120', Rule::unique('teams')->where('workspace_id', $team->workspace_id)->ignore($team->id)],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);
        $team->update($validated);

        return response()->json(['data' => $this->teamData($team->load('members:id,name,email,avatar_path')->loadCount('projects'))]);
    }

    public function destroy(Request $request, Team $team): JsonResponse
    {
        Gate::authorize('update', $team->workspace);
        $team->delete();

        return response()->json(status: 204);
    }

    public function addMember(Request $request, Team $team): JsonResponse
    {
        Gate::authorize('update', $team->workspace);
        $validated = $request->validate([
            'user_id' => ['required', Rule::exists('workspace_members', 'user_id')->where('workspace_id', $team->workspace_id)->where('status', 'active')],
            'role' => ['nullable', Rule::in(['lead', 'member'])],
        ]);
        $team->members()->syncWithoutDetaching([$validated['user_id'] => ['role' => $validated['role'] ?? 'member']]);

        return response()->json(['data' => $this->teamData($team->load('members:id,name,email,avatar_path')->loadCount('projects'))], 201);
    }

    public function removeMember(Request $request, Team $team, int $userId): JsonResponse
    {
        Gate::authorize('update', $team->workspace);
        $team->members()->detach($userId);

        return response()->json(status: 204);
    }

    /** @return array{id: int, name: string, description: ?string, projects_count: int, members: mixed} */
    private function teamData(Team $team): array
    {
        return [
            'id' => $team->id,
            'name' => $team->name,
            'description' => $team->description,
            'projects_count' => (int) $team->projects_count,
            'members' => $team->members->map(fn ($member): array => ['id' => $member->id, 'name' => $member->name, 'email' => $member->email, 'role' => $member->pivot->role, 'avatar_url' => $member->avatar_path ? asset('storage/'.$member->avatar_path) : null])->values(),
        ];
    }
}
