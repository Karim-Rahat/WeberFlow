<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\WorkspaceUpdated;
use App\Http\Controllers\Controller;
use App\Models\Portfolio;
use App\Models\Project;
use App\Models\Workspace;
use App\WorkspaceRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class PortfolioController extends Controller
{
    public function index(Request $request, Workspace $workspace): JsonResponse
    {
        Gate::authorize('view', $workspace);
        $portfolios = $workspace->portfolios()->with(['owner:id,name', 'projects', 'statusUpdates'])->get();

        return response()->json(['data' => $portfolios->map(fn (Portfolio $portfolio): array => $this->portfolioData($request, $portfolio, $workspace))]);
    }

    public function store(Request $request, Workspace $workspace): JsonResponse
    {
        $this->authorizeCreate($request, $workspace);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:5000'],
            'color' => ['nullable', Rule::in(['green', 'blue', 'purple', 'orange', 'red', 'gray'])],
            'project_ids' => ['nullable', 'array'],
            'project_ids.*' => ['integer', Rule::exists('projects', 'id')->where('workspace_id', $workspace->id)],
        ]);
        $portfolio = $workspace->portfolios()->create([...collect($validated)->except('project_ids')->all(), 'color' => $validated['color'] ?? 'green', 'owner_id' => $request->user()->id]);
        $portfolio->projects()->sync($validated['project_ids'] ?? []);
        WorkspaceUpdated::dispatch($workspace->id, 'portfolios', $portfolio->id, 'created');

        return response()->json(['data' => $this->portfolioData($request, $portfolio->load(['owner:id,name', 'projects', 'statusUpdates']), $workspace)], 201);
    }

    public function show(Request $request, Portfolio $portfolio): JsonResponse
    {
        $this->ensureCurrentWorkspace($request, $portfolio);

        return response()->json(['data' => $this->portfolioData($request, $portfolio->load(['owner:id,name', 'projects', 'statusUpdates.author:id,name']), $request->user()->currentWorkspace)]);
    }

    public function update(Request $request, Portfolio $portfolio): JsonResponse
    {
        $this->ensureCurrentWorkspace($request, $portfolio);
        $this->authorizeEdit($request, $portfolio);
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:5000'],
            'color' => ['sometimes', Rule::in(['green', 'blue', 'purple', 'orange', 'red', 'gray'])],
            'project_ids' => ['sometimes', 'array'],
            'project_ids.*' => ['integer', Rule::exists('projects', 'id')->where('workspace_id', $portfolio->workspace_id)],
        ]);
        $portfolio->update(collect($validated)->except('project_ids')->all());

        if (array_key_exists('project_ids', $validated)) {
            $portfolio->projects()->sync($validated['project_ids']);
        }

        WorkspaceUpdated::dispatch($portfolio->workspace_id, 'portfolios', $portfolio->id, 'updated');

        return response()->json(['data' => $this->portfolioData($request, $portfolio->load(['owner:id,name', 'projects', 'statusUpdates']), $request->user()->currentWorkspace)]);
    }

    public function destroy(Request $request, Portfolio $portfolio): JsonResponse
    {
        $this->ensureCurrentWorkspace($request, $portfolio);
        $this->authorizeEdit($request, $portfolio);
        $portfolio->delete();
        WorkspaceUpdated::dispatch($portfolio->workspace_id, 'portfolios', $portfolio->id, 'deleted');

        return response()->json(status: 204);
    }

    /**
     * Only projects the user may see are listed, so a portfolio never leaks
     * the names of private projects.
     *
     * @return array<string, mixed>
     */
    private function portfolioData(Request $request, Portfolio $portfolio, Workspace $workspace): array
    {
        $projects = $portfolio->projects->filter(fn (Project $project): bool => $request->user()->can('view', $project))->values();
        $latest = $portfolio->statusUpdates->first();

        return [
            'id' => $portfolio->id,
            'name' => $portfolio->name,
            'description' => $portfolio->description,
            'color' => $portfolio->color,
            'owner' => ['id' => $portfolio->owner->id, 'name' => $portfolio->owner->name],
            'can_edit' => $portfolio->owner_id === $request->user()->id || $request->user()->can('update', $workspace),
            'progress' => $projects->isEmpty() ? 0 : (int) round($projects->avg(fn (Project $project): int => $project->progress())),
            'latest_status' => $latest ? ['status' => $latest->status, 'title' => $latest->title, 'created_at' => $latest->created_at->toISOString()] : null,
            'status_updates' => $portfolio->relationLoaded('statusUpdates') && $portfolio->statusUpdates->first()?->relationLoaded('author')
                ? $portfolio->statusUpdates->map(fn ($update): array => ['id' => $update->id, 'status' => $update->status, 'title' => $update->title, 'body' => $update->body, 'author' => ['id' => $update->author->id, 'name' => $update->author->name], 'created_at' => $update->created_at->toISOString()])
                : [],
            'projects' => $projects->map(fn (Project $project): array => [
                'id' => $project->id,
                'name' => $project->name,
                'status' => $project->status,
                'due_date' => $project->due_date?->toDateString(),
                'progress' => $project->progress(),
                'tasks_count' => $project->tasks()->count(),
                'overdue_count' => $project->tasks()->where('status', '!=', 'complete')->whereDate('due_date', '<', today())->count(),
            ]),
        ];
    }

    private function authorizeCreate(Request $request, Workspace $workspace): void
    {
        abort_unless($request->user()->hasWorkspaceRole($workspace, WorkspaceRole::Owner, WorkspaceRole::Admin, WorkspaceRole::Member), 403);
    }

    private function authorizeEdit(Request $request, Portfolio $portfolio): void
    {
        abort_unless($portfolio->owner_id === $request->user()->id || Gate::allows('update', $request->user()->currentWorkspace), 403);
    }

    private function ensureCurrentWorkspace(Request $request, Portfolio $portfolio): void
    {
        abort_unless($request->user()->current_workspace_id === $portfolio->workspace_id, 404);
    }
}
