<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\TaskChanged;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTaskTagRequest;
use App\Models\Tag;
use App\Models\Task;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class TaskTagController extends Controller
{
    /**
     * Tag the task, creating the tag in the workspace when no tag has that name yet.
     */
    public function store(StoreTaskTagRequest $request, Task $task): JsonResponse
    {
        $this->authorizeTask($request, $task);

        $tag = $task->workspace->tags()->where('name', $request->validated('name'))->first()
            ?? $task->workspace->tags()->create(['name' => $request->validated('name')]);
        $task->tags()->syncWithoutDetaching([$tag->id]);
        TaskChanged::dispatch($task, 'tags.updated');

        return response()->json(['data' => $this->tags($task)], 201);
    }

    public function destroy(Request $request, Task $task, Tag $tag): JsonResponse
    {
        $this->authorizeTask($request, $task);
        $task->tags()->detach($tag->id);
        TaskChanged::dispatch($task, 'tags.updated');

        return response()->json(['data' => $this->tags($task)]);
    }

    /** @return list<array{id: int, name: string, color: string|null}> */
    private function tags(Task $task): array
    {
        return $task->tags()->get()->map(fn (Tag $tag): array => ['id' => $tag->id, 'name' => $tag->name, 'color' => $tag->color])->all();
    }

    private function authorizeTask(Request $request, Task $task): void
    {
        abort_unless($request->user()->current_workspace_id === $task->workspace_id, 404);
        Gate::authorize('update', $task->project);
    }
}
