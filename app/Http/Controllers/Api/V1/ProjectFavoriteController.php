<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ProjectFavoriteController extends Controller
{
    public function store(Request $request, Project $project): JsonResponse
    {
        $this->ensureCurrentWorkspace($request, $project);
        Gate::authorize('view', $project);
        $project->favoritedBy()->syncWithoutDetaching([$request->user()->id]);

        return response()->json(['data' => ['project_id' => $project->id, 'is_favorite' => true]]);
    }

    public function destroy(Request $request, Project $project): JsonResponse
    {
        $this->ensureCurrentWorkspace($request, $project);
        $project->favoritedBy()->detach($request->user()->id);

        return response()->json(['data' => ['project_id' => $project->id, 'is_favorite' => false]]);
    }

    private function ensureCurrentWorkspace(Request $request, Project $project): void
    {
        abort_unless($request->user()->current_workspace_id === $project->workspace_id, 404);
    }
}
