<?php

namespace App\Http\Requests\CourtFront;

use Illuminate\Foundation\Http\FormRequest;

class UploadCourtFrontImageRequest extends FormRequest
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
        $maxKilobytes = $this->routeIs('*.cover') ? 10240 : 5120;

        return [
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.$maxKilobytes],
        ];
    }
}
