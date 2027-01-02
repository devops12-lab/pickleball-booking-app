<?php

namespace App\Http\Requests\Staff;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UpdateStaffCredentialsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** Sign-in compares emails in small letters. */
    protected function prepareForValidation(): void
    {
        if ($this->has('email')) {
            $this->merge(['email' => mb_strtolower(trim((string) $this->input('email')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $userId = $this->route('membership')?->user_id
            ?? $this->route('user')?->id
            ?? $this->route('user');

        return [
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($userId)],
            'password' => ['sometimes', 'required', 'string', 'confirmed', Password::min(8)->letters()->numbers()],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $password = 'Use at least 8 characters with a letter and a number.';

        return [
            'email.required' => 'Enter the email they will sign in with.',
            'email.email' => 'Enter a valid email address.',
            'email.unique' => 'This email already has a CourtFlex account.',
            'password.required' => $password,
            'password.min' => $password,
            'password.letters' => $password,
            'password.numbers' => $password,
            'password.confirmed' => 'The two passwords are not the same.',
        ];
    }
}
