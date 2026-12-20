<?php

namespace Database\Factories;

use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeam;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OpenPlayTeam>
 */
class OpenPlayTeamFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'open_play_session_id' => OpenPlaySession::factory(),
            'name' => 'Team '.fake()->unique()->numberBetween(1, 999),
            'seed' => null,
            'status' => 'active',
            'version' => 1,
        ];
    }
}
