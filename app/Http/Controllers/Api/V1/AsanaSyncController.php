<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\ContinueAsanaSync;
use App\Models\AsanaSync;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AsanaSyncController extends Controller
{
    /**
     * The latest dry run and import of this workspace, with whether an import can carry on.
     */
    public function show(Workspace $workspace): JsonResponse
    {
        Gate::authorize('update', $workspace);

        return response()->json(['data' => $this->state($workspace)]);
    }

    /**
     * Start a dry run or an import. An import that stopped part-way carries on from where it was,
     * unless restart is asked for.
     */
    public function store(Request $request, Workspace $workspace): JsonResponse
    {
        Gate::authorize('update', $workspace);
        $validated = $request->validate([
            'dry_run' => ['required', 'boolean'],
            'restart' => ['sometimes', 'boolean'],
        ]);

        abort_if(blank(config('services.asana.token')), 422, 'Add ASANA_ACCESS_TOKEN to the server .env file to connect Asana.');
        AsanaSync::closeAbandoned($workspace->id);
        abort_if(
            AsanaSync::query()->where('workspace_id', $workspace->id)->whereIn('status', AsanaSync::UNFINISHED)->exists(),
            409,
            'An Asana import or check is already running for this workspace.',
        );

        $dryRun = (bool) $validated['dry_run'];
        $stopped = $dryRun || ($validated['restart'] ?? false) ? null : $this->resumable($workspace);

        if ($stopped) {
            $stopped->forceFill(['status' => 'queued', 'error' => null, 'finished_at' => null])->save();
            $sync = $stopped;
        } else {
            $sync = AsanaSync::query()->create([
                'workspace_id' => $workspace->id,
                'user_id' => $request->user()->id,
                'dry_run' => $dryRun,
                'status' => 'queued',
                'options' => ['archived' => true],
            ]);
        }

        ContinueAsanaSync::dispatch($sync->id);

        return response()->json(['data' => $this->state($workspace)], 202);
    }

    public function cancel(Workspace $workspace, AsanaSync $asanaSync): JsonResponse
    {
        Gate::authorize('update', $workspace);
        abort_unless($asanaSync->workspace_id === $workspace->id, 404);

        if ($asanaSync->status === 'queued') {
            $asanaSync->forceFill(['status' => 'cancelled', 'finished_at' => now()])->save();
        } elseif ($asanaSync->status === 'running') {
            // A worker stops at its next task; with none at work right now, stop at once.
            $asanaSync->forceFill($asanaSync->isIdle() ? ['status' => 'cancelled', 'finished_at' => now()] : ['status' => 'cancelling'])->save();
        }

        return response()->json(['data' => $this->state($workspace)]);
    }

    /**
     * Choose the Asana projects this workspace leaves out of imports and checks.
     */
    public function skip(Request $request, Workspace $workspace): JsonResponse
    {
        Gate::authorize('update', $workspace);
        $validated = $request->validate([
            'project_gids' => ['present', 'array', 'max:1000'],
            'project_gids.*' => ['string', 'regex:/^\d{1,32}$/'],
        ]);

        $workspace->forceFill(['settings' => [...($workspace->settings ?? []), 'asana_skipped_projects' => array_values(array_unique($validated['project_gids']))]])->save();

        return response()->json(['data' => $this->state($workspace)]);
    }

    private function resumable(Workspace $workspace): ?AsanaSync
    {
        $latest = AsanaSync::query()->where('workspace_id', $workspace->id)->where('dry_run', false)->latest('id')->first();

        return in_array($latest?->status, ['cancelled', 'failed'], true) ? $latest : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function state(Workspace $workspace): array
    {
        AsanaSync::closeAbandoned($workspace->id);
        $latest = fn (bool $dryRun): ?array => AsanaSync::query()
            ->with('user:id,name')
            ->where('workspace_id', $workspace->id)
            ->where('dry_run', $dryRun)
            // A teams-only pass from the command line is not the import Settings reports on.
            ->where(fn ($query) => $query->whereNull('options->teams_only')->orWhere('options->teams_only', false))
            ->latest('id')
            ->first()
            ?->toApi();

        return [
            'connected' => filled(config('services.asana.token')),
            'skipped_projects' => $workspace->fresh()->settings['asana_skipped_projects'] ?? [],
            'check' => $latest(true),
            'import' => $latest(false),
            'can_resume' => $this->resumable($workspace) !== null,
        ];
    }
}
