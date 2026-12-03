<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\WorkspaceUpdated;
use App\Http\Controllers\Controller;
use App\Models\Goal;
use App\Models\Portfolio;
use App\Models\Project;
use App\Models\StatusUpdate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StatusUpdateController extends Controller
{
    public function index(Request $request, string $subjectType, int $subjectId): JsonResponse
    {
        $subject = $this->subject($request, $subjectType, $subjectId);

        return response()->json(['data' => $subject->statusUpdates()->with('author:id,name')->get()->map(fn (StatusUpdate $update): array => $this->updateData($update))]);
    }

    public function store(Request $request, string $subjectType, int $subjectId): JsonResponse
    {
        $subject = $this->subject($request, $subjectType, $subjectId);
        $this->authorizeEdit($request, $subject);
        $validated = $request->validate([
            'status' => ['required', Rule::in(['on_track', 'at_risk', 'off_track', 'on_hold', 'complete'])],
            'title' => ['required', 'string', 'max:160'],
            'body' => ['nullable', 'string', 'max:10000'],
        ]);
        $update = $subject->statusUpdates()->create([...$validated, 'workspace_id' => $subject->workspace_id, 'author_id' => $request->user()->id]);

        if ($subject instanceof Project || $subject instanceof Goal) {
            $subject->update(['status' => $validated['status'] === 'on_hold' ? 'at_risk' : $validated['status']]);
        }

        WorkspaceUpdated::dispatch($subject->workspace_id, $subjectType, $subject->id, 'status_posted');

        return response()->json(['data' => $this->updateData($update->load('author:id,name'))], 201);
    }

    private function subject(Request $request, string $subjectType, int $subjectId): Project|Portfolio|Goal
    {
        $subject = match ($subjectType) {
            'projects' => Project::query()->findOrFail($subjectId),
            'portfolios' => Portfolio::query()->findOrFail($subjectId),
            'goals' => Goal::query()->findOrFail($subjectId),
            default => abort(404),
        };
        abort_unless($request->user()->current_workspace_id === $subject->workspace_id, 404);

        if ($subject instanceof Project) {
            Gate::authorize('view', $subject);
        }

        return $subject;
    }

    private function authorizeEdit(Request $request, Model $subject): void
    {
        if ($subject instanceof Project) {
            Gate::authorize('update', $subject);

            return;
        }

        $workspace = $request->user()->currentWorkspace;
        abort_unless($subject->owner_id === $request->user()->id || Gate::allows('update', $workspace), 403);
    }

    /** @return array<string, mixed> */
    private function updateData(StatusUpdate $update): array
    {
        return ['id' => $update->id, 'status' => $update->status, 'title' => $update->title, 'body' => $update->body, 'author' => ['id' => $update->author->id, 'name' => $update->author->name], 'created_at' => $update->created_at->toISOString()];
    }
}
