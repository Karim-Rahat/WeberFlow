<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\WorkspaceUpdated;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreSectionRequest;
use App\Http\Requests\UpdateSectionRequest;
use App\Models\Project;
use App\Models\ProjectSection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ProjectSectionController extends Controller
{
    public function store(StoreSectionRequest $request, Project $project): JsonResponse
    {
        abort_unless($request->user()->current_workspace_id === $project->workspace_id, 404);
        Gate::authorize('update', $project);

        $section = $project->sections()->create([
            'name' => $request->string('name')->toString(),
            'position' => ((int) $project->sections()->max('position')) + 1,
        ]);

        return response()->json(['data' => $section->refresh()], 201);
    }

    /**
     * Rename a section, turn "mark tasks complete when moved here" on or off, or move it to a new position.
     */
    public function update(UpdateSectionRequest $request, ProjectSection $projectSection): JsonResponse
    {
        $project = $this->authorizeSection($request, $projectSection);

        DB::transaction(function () use ($request, $project, $projectSection): void {
            $projectSection->update($request->safe()->only(['name', 'completes_tasks']));

            if ($request->has('position')) {
                $order = $project->sections()->whereKeyNot($projectSection->id)->pluck('id');
                $order->splice(min($request->integer('position'), $order->count()), 0, [$projectSection->id]);
                $order->values()->each(fn (int $id, int $position) => ProjectSection::query()->whereKey($id)->update(['position' => $position]));
            }
        });

        $this->broadcast($project);

        return response()->json(['data' => $projectSection->refresh()]);
    }

    /**
     * Delete a section. Its tasks move to the first remaining section rather than being deleted.
     */
    public function destroy(Request $request, ProjectSection $projectSection): JsonResponse
    {
        $project = $this->authorizeSection($request, $projectSection);
        $fallbackSectionId = $project->sections()->whereKeyNot($projectSection->id)->orderBy('completes_tasks')->value('id');

        DB::transaction(function () use ($projectSection, $fallbackSectionId): void {
            $projectSection->tasks()->update(['section_id' => $fallbackSectionId]);
            $projectSection->delete();
        });

        $this->broadcast($project);

        return response()->json(status: 204);
    }

    private function authorizeSection(Request $request, ProjectSection $projectSection): Project
    {
        $project = $projectSection->project;
        abort_unless($request->user()->current_workspace_id === $project->workspace_id, 404);
        Gate::authorize('update', $project);

        return $project;
    }

    private function broadcast(Project $project): void
    {
        WorkspaceUpdated::dispatch($project->workspace_id, 'projects', $project->id, 'sections_updated');
    }
}
