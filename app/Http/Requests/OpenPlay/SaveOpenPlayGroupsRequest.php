<?php

namespace App\Http\Requests\OpenPlay;

use App\Services\OpenPlay\SkillGroups;
use App\Support\OpenPlay\GameRules;
use App\Support\OpenPlay\GroupPlayoffs;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveOpenPlayGroupsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', $this->route('session'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'assignment' => ['nullable', 'string', Rule::in(SkillGroups::ASSIGNMENTS)],
            'allow_mixed' => ['nullable', 'boolean'],
            // Empty goes back to one queue for the whole session.
            'groups' => ['present', 'array', 'max:20'],
            'groups.*.id' => ['nullable', 'integer'],
            'groups.*.court_ids' => ['required', 'array', 'min:1'],
            'groups.*.court_ids.*' => ['integer'],
            ...self::groupRules('groups'),
        ];
    }

    /**
     * A group's own settings, for this form and the one that creates a session.
     *
     * @return array<string, mixed>
     */
    public static function groupRules(string $prefix): array
    {
        return [
            $prefix.'.*.name' => ['required', 'string', 'max:60'],
            $prefix.'.*.levels' => ['nullable', 'array'],
            $prefix.'.*.levels.*' => ['string', Rule::in(SkillGroups::LEVELS)],
            $prefix.'.*.min_rating' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            $prefix.'.*.max_rating' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            $prefix.'.*.max_players' => ['nullable', 'integer', 'min:2', 'max:200'],
            $prefix.'.*.match_format' => ['nullable', 'string', 'in:fair_queue,fifo,random,winners_stay,winners_vs_winners,king_of_court,round_robin,skill_based'],
            $prefix.'.*.games_per_player' => ['nullable', 'integer', 'min:1', 'max:50'],
            ...GameRules::validation($prefix.'.*.'),
            ...GroupPlayoffs::validation($prefix.'.*.playoff_config'),
            $prefix.'.*.auto_match' => ['nullable', 'boolean'],
            $prefix.'.*.rules' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'groups.max' => 'A session can have up to 20 groups.',
            'groups.*.name.required' => 'Name this group.',
            'groups.*.name.max' => 'Keep the name under 60 characters.',
            'groups.*.court_ids.required' => 'Choose at least one court.',
            'groups.*.court_ids.min' => 'Choose at least one court.',
            'groups.*.max_players.min' => 'A group needs room for at least 2 players.',
            'groups.*.target_score.in' => 'Games go to 11, 15 or 21.',
            'groups.*.score_cap.*' => 'Set the cap from the target score up to 10 points above it, or leave it empty.',
            'groups.*.time_limit_minutes.*' => 'Set a match time of 5 to 120 minutes, or leave it empty.',
            'groups.*.playoff_config.qualify_count.*' => 'Send 2 to 64 players to the playoffs.',
            'groups.*.games_per_player.max' => 'Choose up to 50 games.',
        ];
    }
}
