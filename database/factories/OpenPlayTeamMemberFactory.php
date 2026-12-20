<?php

namespace Database\Factories;

use App\Models\OpenPlayParticipant;
use App\Models\OpenPlayTeam;
use App\Models\OpenPlayTeamMember;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OpenPlayTeamMember>
 */
class OpenPlayTeamMemberFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'open_play_team_id' => OpenPlayTeam::factory(),
            'open_play_participant_id' => OpenPlayParticipant::factory(),
        ];
    }
}
