<?php

namespace App\Http\Requests\Auth;

use App\Models\WorkspaceInvitation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'confirmed', Password::defaults()],
            'workspace_name' => [Rule::requiredIf(fn (): bool => ! $this->hasPendingInvitation()), 'nullable', 'string', 'max:120'],
            'timezone' => ['required', 'timezone:all'],
        ];
    }

    /**
     * Invited people join the inviting workspace, so they need not name one of their own.
     */
    public function hasPendingInvitation(): bool
    {
        return WorkspaceInvitation::query()->pending()->where('email', Str::lower((string) $this->input('email')))->exists();
    }
}
