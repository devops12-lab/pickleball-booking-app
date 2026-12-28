<?php

namespace App\Http\Requests\OpenPlay;

use App\Rules\DuprChoice;
use App\Services\OpenPlay\CoHosts;
use App\Services\OpenPlay\SkillGroups;
use App\Support\EventVisibility;
use App\Support\OpenPlay\GameRules;
use App\Support\OpenPlay\JoinRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOpenPlaySessionRequest extends FormRequest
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
            'organizer_type' => ['required', 'string', 'in:venue,community,personal'],
            'organizer_id' => ['required_if:organizer_type,venue,community', 'nullable', 'integer'],
            // external: a place that isn't on CourtFlex, with courts the host names.
            'venue_mode' => ['nullable', 'string', 'in:registered,external'],
            'venue_id' => ['exclude_if:venue_mode,external', 'required', 'integer', 'exists:tenants,id'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'rules' => ['nullable', 'string', 'max:3000'],
            'cancellation_policy' => ['nullable', 'string', 'max:1000'],
            'min_participants' => ['nullable', 'integer', 'min:2', 'max:200'],
            ...GameRules::validation(),
            'score_cap' => ['nullable', 'integer', GameRules::capRule((int) ($this->input('target_score') ?: 11))],
            'co_host_ids' => ['nullable', 'array', 'max:'.CoHosts::MAX],
            'co_host_ids.*' => ['integer'],
            'group_setup' => ['nullable', 'array'],
            'group_setup.assignment' => ['nullable', 'string', Rule::in(SkillGroups::ASSIGNMENTS)],
            'group_setup.allow_mixed' => ['nullable', 'boolean'],
            'group_setup.groups' => ['nullable', 'array', 'max:20'],
            // Places in the list of courts sent with this session.
            'group_setup.groups.*.courts' => ['required', 'array', 'min:1'],
            'group_setup.groups.*.courts.*' => ['integer', 'min:0'],
            ...SaveOpenPlayGroupsRequest::groupRules('group_setup.groups'),
            ...JoinRules::validation(),
            'session_type' => ['nullable', 'string', 'in:open_play,beginner,intermediate,advanced,competitive,social,tournament'],
            'skill_level' => ['nullable', 'string', 'in:all,beginner,novice,intermediate,advanced,pro'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'registration_deadline' => ['nullable', 'date', 'before_or_equal:starts_at'],
            'capacity' => ['required', 'integer', 'min:4', 'max:200'],
            'fee' => ['nullable', 'regex:/^\d+(\.\d{1,2})?$/'],
            'member_fee' => ['nullable', 'regex:/^\d+(\.\d{1,2})?$/'],
            'visibility' => ['nullable', 'string', Rule::in(EventVisibility::OPTIONS)],
            'members_only' => ['nullable', 'boolean'],
            'court_ids' => ['exclude_if:venue_mode,external', 'required', 'array', 'min:1'],
            'court_ids.*' => ['integer'],
            'team_mode' => ['nullable', 'string', 'in:ad_hoc,fixed_partners'],
            'play_mode' => ['nullable', 'string', 'in:singles,doubles'],
            // Whether confirmed results count toward the players' rankings.
            'is_ranked' => ['nullable', 'boolean'],
            'dupr_enabled' => ['nullable', 'boolean', new DuprChoice],
            'rounds_planned' => ['nullable', 'integer', 'min:1', 'max:32'],
            'status' => ['nullable', 'string', 'in:draft,published'],
            'automation_mode' => ['nullable', 'string', 'in:manual,semi_auto,full_auto'],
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
            'capacity.min' => 'Choose between 4 and 200 players.',
            'capacity.max' => 'Choose between 4 and 200 players.',
            'registration_deadline.before_or_equal' => 'Registration has to close at or before the start time.',
            'ends_at.after' => 'The session must end after it starts.',
            'fee.regex' => 'Enter the fee in pesos, or 0 for free.',
            'member_fee.regex' => 'Enter the member fee in pesos, or 0.',
            'group_setup.groups.*.name.required' => 'Name every group.',
            'group_setup.groups.*.courts.*' => 'Choose at least one court for every group.',
            'rules.max' => 'Keep the rules under 3,000 characters.',
            'cancellation_policy.max' => 'Keep the refund policy under 1,000 characters.',
            'min_participants.*' => 'Choose at least 2 players, or leave it empty.',
            'target_score.in' => 'Games go to 11, 15 or 21.',
            'win_by.in' => 'Games are won by 1 or 2 points.',
            'time_limit_minutes.*' => 'Set a match time of 5 to 120 minutes, or leave it empty.',
            'join_rules.offer_minutes.*' => 'Hold a spot for 5 minutes to 2 days.',
            'join_rules.guests_per_player.*' => 'Allow up to 4 guests for each player.',
            'join_rules.payment_hours.*' => 'Give players 1 hour to 14 days to pay.',
            'court_ids.required' => 'Choose at least one court.',
        ];
    }
}
