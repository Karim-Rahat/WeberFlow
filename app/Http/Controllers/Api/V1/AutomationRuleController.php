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
        $validated = $request->validate($this->rules($project, true));

        if ($validated['trigger'] === 'due_soon' && blank($validated['trigger_value'] ?? null)) {
            $validated['trigger_value'] = '1';
        }

        $rule = $project->automationRules()->create([...$validated, 'creator_id' => $request->user()->id]);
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
            'action_value' => ['nullable', 'string', 'max:2000', Rule::requiredIf(fn (): bool => in_array(request('action'), AutomationRule::ACTIONS_WITH_VALUE, true))],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function ensureCurrentWorkspace(Request $request, Project $project): void
    {
        abort_unless($request->user()->current_workspace_id === $project->workspace_id, 404);
    }
}
