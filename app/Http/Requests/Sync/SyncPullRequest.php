<?php

namespace App\Http\Requests\Sync;

use Illuminate\Foundation\Http\FormRequest;

class SyncPullRequest extends FormRequest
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
        $maxLimit = (int) config('sync.max_pull_limit', 250);

        return [
            'device_id' => ['required', 'string', 'max:64'],
            'cursor' => ['required', 'integer', 'min:0'],
            'ack_cursor' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1', "max:{$maxLimit}"],
        ];
    }
}
