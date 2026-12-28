<?php

namespace Database\Factories;

use App\Models\MatchResultSubmission;
use App\Models\OpenPlaySession;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MatchResultSubmission>
 */
class MatchResultSubmissionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'open_play_match_id' => fn (): int => OpenPlaySession::factory()->create()->matches()->create([
                'team_a' => [],
                'team_b' => [],
                'status' => 'completed',
                'score' => '11-5',
                'winner_side' => 0,
            ])->id,
            'submitted_by' => User::factory(),
            'score' => '5-11',
            'winner_side' => 1,
            'recorded_score' => '11-5',
            'recorded_winner_side' => 0,
            'status' => MatchResultSubmission::STATUS_PENDING,
        ];
    }
}
