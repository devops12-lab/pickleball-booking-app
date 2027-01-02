<?php

namespace App\Http\Requests\OpenPlay;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;

class SearchOpenCourtsRequest extends FormRequest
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
            'starts_at' => ['bail', 'required', 'date', 'after:now'],
            'ends_at' => ['bail', 'required', 'date', 'after:starts_at', function (string $attribute, mixed $value, Closure $fail): void {
                $minutes = strtotime((string) $this->input('starts_at')) === false
                    ? 0
                    : Carbon::parse((string) $this->input('starts_at'))->diffInMinutes(Carbon::parse((string) $value));

                if ($minutes < 60 || $minutes > 360) {
                    $fail('Sessions run between 1 and 6 hours.');
                }
            }],
            'q' => ['nullable', 'string', 'max:80'],
            'lat' => ['nullable', 'required_with:lng', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'required_with:lat', 'numeric', 'between:-180,180'],
            'radius_km' => ['nullable', 'numeric', 'min:1', 'max:500'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'starts_at.after' => 'That time has already passed.',
            'starts_at.*' => 'Choose when the session starts.',
            'ends_at.after' => 'The session must end after it starts.',
            'lat.*' => "We couldn't read your location. Try again.",
            'lng.*' => "We couldn't read your location. Try again.",
        ];
    }
}
