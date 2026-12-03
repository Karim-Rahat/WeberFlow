<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProjectRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:5000'],
            'status' => ['nullable', Rule::in(['on_track', 'at_risk', 'off_track', 'complete'])],
            'start_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'privacy' => ['nullable', Rule::in(['workspace', 'private'])],
            'team_id' => ['nullable', Rule::exists('teams', 'id')->where('workspace_id', $this->route('workspace')?->getKey())],
        ];
    }
}
