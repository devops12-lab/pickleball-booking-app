<?php

namespace App\Http\Requests\OpenPlay;

use Illuminate\Foundation\Http\FormRequest;

class CopyOpenPlaySessionRequest extends FormRequest
{
    public const int MAX_DATES = 26;

    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('session'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'dates' => ['required', 'array', 'min:1', 'max:'.self::MAX_DATES],
            'dates.*' => ['required', 'date', 'distinct', 'before:+2 years'],
            'status' => ['nullable', 'string', 'in:draft,published'],
            // The dates belong together, such as every Friday.
            'repeats' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'dates.required' => 'Choose at least one date.',
            'dates.max' => 'Choose up to '.self::MAX_DATES.' dates at a time.',
            'dates.*.date' => 'Choose a valid date and time.',
            'dates.*.distinct' => 'Choose each date once.',
            'dates.*.before' => 'Choose dates within the next two years.',
        ];
    }
}
