<?php

namespace App\Http\Requests\Sync;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SyncResolveConflictRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'resolution' => ['required', 'string', Rule::in(['retry', 'keep_server', 'apply_local', 'merge', 'dismiss'])],
            'notes' => ['nullable', 'string', 'max:500'],
            'merged_payload' => ['nullable', 'array'],
        ];
    }
}
