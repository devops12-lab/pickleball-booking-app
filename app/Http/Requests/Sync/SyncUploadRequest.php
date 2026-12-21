<?php

namespace App\Http\Requests\Sync;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SyncUploadRequest extends FormRequest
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
        $maxKb = (int) config('sync.uploads.max_file_size_kb', 5120);
        /** @var list<string> $allowedMimes */
        $allowedMimes = config('sync.uploads.allowed_mimes', ['jpg', 'jpeg', 'png', 'webp', 'pdf']);

        return [
            'device_id' => ['required', 'string', 'max:64'],
            'client_upload_id' => ['required', 'string', 'max:64'],
            'idempotency_key' => ['required', 'string', 'max:100'],
            'entity_type' => ['required', 'string', Rule::in(['booking_receipt', 'player_avatar', 'court_image', 'open_play_receipt'])],
            'entity_id' => ['nullable', 'string', 'max:64'],
            'file' => ['required', 'file', "max:{$maxKb}", 'mimes:'.implode(',', $allowedMimes)],
        ];
    }
}
