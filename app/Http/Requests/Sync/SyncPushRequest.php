<?php

namespace App\Http\Requests\Sync;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SyncPushRequest extends FormRequest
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
        $maxBatch = (int) config('sync.max_push_batch_size', 50);

        return [
            'device_id' => ['required', 'string', 'max:64'],
            'operations' => ['required', 'array', 'min:1', "max:{$maxBatch}"],
            'operations.*.id' => ['required', 'string', 'max:64'],
            'operations.*.idempotency_key' => ['required', 'string', 'max:100'],
            'operations.*.entity_type' => ['required', 'string', 'max:50'],
            'operations.*.entity_id' => ['nullable', 'string', 'max:64'],
            'operations.*.client_temp_id' => ['nullable', 'string', 'max:64'],
            'operations.*.depends_on_operation_id' => ['nullable', 'string', 'max:64'],
            'operations.*.operation' => ['required', 'string', Rule::in(['CREATE', 'UPDATE', 'DELETE', 'create', 'update', 'delete'])],
            'operations.*.base_version' => ['nullable', 'integer', 'min:0'],
            'operations.*.payload' => ['required', 'array'],
        ];
    }
}
