<?php

namespace App\Http\Requests\OpenPlay;

use App\Services\OpenPlay\RoundSchedules;
use Illuminate\Foundation\Http\FormRequest;

/** Settings for each line's schedule: to preview, or with a token to save. */
class ScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', $this->route('session')) ?? false;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $isSaving = $this->isMethod('put');

        return [
            'lines' => ['required', 'array', 'min:1', 'max:20'],
            'lines.*.group_id' => ['nullable', 'integer', 'distinct'],
            'lines.*.target' => [$isSaving ? 'required' : 'nullable', 'in:rounds,games,everyone'],
            'lines.*.amount' => ['nullable', 'required_if:lines.*.target,rounds,games', 'integer', 'min:1', 'max:'.RoundSchedules::MAX_ROUNDS],
            'lines.*.minutes' => ['nullable', 'integer', 'min:5', 'max:90'],
            'lines.*.break' => ['nullable', 'integer', 'min:0', 'max:60'],
            'lines.*.synchronized' => ['nullable', 'boolean'],
            'lines.*.seed' => [$isSaving ? 'required' : 'nullable', 'integer', 'min:1', 'max:2147483647'],
            'lines.*.token' => [$isSaving ? 'required' : 'nullable', 'string', 'size:64'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'lines.*.amount.required_if' => 'Enter a number.',
            'lines.*.amount.integer' => 'Enter a whole number.',
            'lines.*.amount.min' => 'Enter 1 or more.',
            'lines.*.amount.max' => 'Enter up to '.RoundSchedules::MAX_ROUNDS.'.',
            'lines.*.minutes.*' => 'Enter 5 to 90 minutes.',
            'lines.*.break.*' => 'Enter 0 to 60 minutes.',
            'lines.*.token.*' => 'Preview the schedule before you save it.',
            'lines.*.seed.*' => 'Preview the schedule before you save it.',
        ];
    }
}
