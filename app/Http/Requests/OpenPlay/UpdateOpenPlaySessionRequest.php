<?php

namespace App\Http\Requests\OpenPlay;

use Illuminate\Foundation\Http\FormRequest;

class UpdateOpenPlaySessionRequest extends FormRequest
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
            'organizer_type' => ['sometimes', 'string', 'in:venue,community,personal'],
            'organizer_id' => ['nullable', 'integer'],
            'venue_id' => ['sometimes', 'integer', 'exists:tenants,id'],
            'title' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'session_type' => ['nullable', 'string', 'in:open_play,beginner,intermediate,advanced,competitive,social,tournament'],
            'skill_level' => ['nullable', 'string', 'in:all,beginner,novice,intermediate,advanced,pro'],
            'starts_at' => ['sometimes', 'date'],
            'ends_at' => ['sometimes', 'date', 'after:starts_at'],
            'registration_deadline' => ['nullable', 'date', 'before_or_equal:starts_at'],
            'capacity' => ['sometimes', 'integer', 'min:4', 'max:64'],
            'fee' => ['nullable', 'regex:/^\d+(\.\d{1,2})?$/'],
            'member_fee' => ['nullable', 'regex:/^\d+(\.\d{1,2})?$/'],
            'members_only' => ['nullable', 'boolean'],
            'court_ids' => ['sometimes', 'array', 'min:1'],
            'court_ids.*' => ['integer'],
            'team_mode' => ['nullable', 'string', 'in:ad_hoc,fixed_partners'],
            'play_mode' => ['nullable', 'string', 'in:singles,doubles'],
            'rounds_planned' => ['nullable', 'integer', 'min:1', 'max:32'],
            'automation_mode' => ['nullable', 'string', 'in:manual,semi_auto,full_auto'],
            'automation_paused' => ['nullable', 'boolean'],
            'match_format' => ['nullable', 'string', 'in:fair_queue,fifo,random_fair,random,winners_stay,winners_vs_winners,king_of_court,round_robin,skill_based'],
            'min_qualifying_games' => ['nullable', 'integer', 'min:1', 'max:50'],
            'max_qualifying_games' => ['nullable', 'integer', 'min:1', 'max:50'],
            'max_consecutive_games' => ['nullable', 'integer', 'min:1', 'max:20'],
            'min_rest_minutes' => ['nullable', 'integer', 'min:0', 'max:120'],
            'playoff_config' => ['nullable', 'array'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'capacity.min' => 'Choose between 4 and 64 players.',
            'capacity.max' => 'Choose between 4 and 64 players.',
            'registration_deadline.before_or_equal' => 'Registration has to close at or before the start time.',
            'ends_at.after' => 'The session must end after it starts.',
            'fee.regex' => 'Enter the fee in pesos, or 0 for free.',
            'member_fee.regex' => 'Enter the member fee in pesos, or 0.',
        ];
    }
}
