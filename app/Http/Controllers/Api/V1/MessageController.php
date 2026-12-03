<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\WorkspaceUpdated;
use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Models\Project;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class MessageController extends Controller
{
    public function index(Request $request, Workspace $workspace): JsonResponse
    {
        Gate::authorize('view', $workspace);
        $visibleProjectIds = $workspace->projects()->visibleTo($request->user(), $workspace)->pluck('id');
        $messages = $workspace->messages()
            ->with(['author:id,name', 'team:id,name', 'project:id,name'])
            ->when($request->integer('team_id'), fn ($query, int $teamId) => $query->where('team_id', $teamId))
            ->when($request->integer('project_id'), fn ($query, int $projectId) => $query->where('project_id', $projectId))
            ->where(fn ($query) => $query->whereNull('project_id')->orWhereIn('project_id', $visibleProjectIds))
            ->limit(100)
            ->get();

        return response()->json(['data' => $messages->map(fn (Message $message): array => $this->messageData($message))]);
    }

    public function store(Request $request, Workspace $workspace): JsonResponse
    {
        Gate::authorize('view', $workspace);
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'body' => ['required', 'string', 'max:20000'],
            'team_id' => ['nullable', Rule::exists('teams', 'id')->where('workspace_id', $workspace->id)],
            'project_id' => ['nullable', Rule::exists('projects', 'id')->where('workspace_id', $workspace->id)],
        ]);

        if (! empty($validated['project_id'])) {
            Gate::authorize('comment', Project::query()->findOrFail($validated['project_id']));
        }

        $message = $workspace->messages()->create([...$validated, 'author_id' => $request->user()->id]);
        WorkspaceUpdated::dispatch($workspace->id, 'messages', $message->id, 'created');

        return response()->json(['data' => $this->messageData($message->load(['author:id,name', 'team:id,name', 'project:id,name']))], 201);
    }

    public function destroy(Request $request, Message $message): JsonResponse
    {
        abort_unless($request->user()->current_workspace_id === $message->workspace_id, 404);
        abort_unless($message->author_id === $request->user()->id || Gate::allows('update', $request->user()->currentWorkspace), 403);
        $message->delete();
        WorkspaceUpdated::dispatch($message->workspace_id, 'messages', $message->id, 'deleted');

        return response()->json(status: 204);
    }

    /** @return array<string, mixed> */
    private function messageData(Message $message): array
    {
        return [
            'id' => $message->id,
            'title' => $message->title,
            'body' => $message->body,
            'author' => ['id' => $message->author->id, 'name' => $message->author->name],
            'team' => $message->team ? ['id' => $message->team->id, 'name' => $message->team->name] : null,
            'project' => $message->project ? ['id' => $message->project->id, 'name' => $message->project->name] : null,
            'created_at' => $message->created_at->toISOString(),
        ];
    }
}
