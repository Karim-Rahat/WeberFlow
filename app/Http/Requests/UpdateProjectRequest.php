<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProjectRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'status' => ['sometimes', 'required', Rule::in(['on_track', 'at_risk', 'off_track', 'complete'])],
            'start_date' => ['sometimes', 'nullable', 'date'],
            'due_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:start_date'],
            'privacy' => ['sometimes', 'required', Rule::in(['workspace', 'private'])],
            'team_id' => ['sometimes', 'nullable', Rule::exists('teams', 'id')->where('workspace_id', $this->route('project')->workspace_id)],
        ];
    }
}
