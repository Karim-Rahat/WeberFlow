<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TagController extends Controller
{
    /**
     * The workspace's tags, offered as suggestions when tagging a task.
     */
    public function index(Request $request, Workspace $workspace): JsonResponse
    {
        abort_unless($request->user()->workspaces()->whereKey($workspace->getKey())->exists(), 404);

        return response()->json(['data' => $workspace->tags()->orderBy('name')->get(['id', 'name', 'color'])]);
    }
}
