<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreCommentRequest extends FormRequest
{
    /**
     * A comment has a plain-text body and, from the rich editor, an optional formatted document.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'body' => ['nullable', 'string', 'max:10000', 'required_without:content'],
            'content' => ['nullable', 'array', 'required_without:body', function (string $attribute, mixed $value, Closure $fail): void {
                if (strlen((string) json_encode($value)) > 200_000) {
                    $fail('This comment is too long.');
                }
            }],
            'content.type' => ['required_with:content', 'in:doc'],
            'content.content' => ['sometimes', 'array'],
        ];
    }
}
