<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\WorkspaceUpdated;
use App\Http\Controllers\Controller;
use App\Models\AutomationRule;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class AutomationRuleController extends Controller
{
    public function index(Request $request, Project $project): JsonResponse
    {
        $this->ensureCurrentWorkspace($request, $project);
        Gate::authorize('view', $project);

        return response()->json(['data' => $project->automationRules()->get()]);
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->ensureCurrentWorkspace($request, $project);
        Gate::authorize('manage', $project);
        $rule = $project->automationRules()->create([...$request->validate($this->rules($project, true)), 'creator_id' => $request->user()->id]);
        WorkspaceUpdated::dispatch($project->workspace_id, 'rules', $rule->id, 'created');

        return response()->json(['data' => $rule->refresh()], 201);
    }

    public function update(Request $request, AutomationRule $automationRule): JsonResponse
    {
        $this->ensureCurrentWorkspace($request, $automationRule->project);
        Gate::authorize('manage', $automationRule->project);
        $automationRule->update($request->validate($this->rules($automationRule->project, false)));

        return response()->json(['data' => $automationRule]);
    }

    public function destroy(Request $request, AutomationRule $automationRule): JsonResponse
    {
        $this->ensureCurrentWorkspace($request, $automationRule->project);
        Gate::authorize('manage', $automationRule->project);
        $automationRule->delete();

        return response()->json(status: 204);
    }

    /** @return array<string, mixed> */
    private function rules(Project $project, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:120'],
            'trigger' => [$required, Rule::in(AutomationRule::TRIGGERS)],
            'trigger_value' => ['nullable', 'string', 'max:60'],
            'action' => [$required, Rule::in(AutomationRule::ACTIONS)],
            'action_value' => ['nullable', 'string', 'max:2000', 'required_if:action,assign_to,set_priority,set_status,move_to_section,add_comment,set_due_in_days'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function ensureCurrentWorkspace(Request $request, Project $project): void
    {
        abort_unless($request->user()->current_workspace_id === $project->workspace_id, 404);
    }
}
