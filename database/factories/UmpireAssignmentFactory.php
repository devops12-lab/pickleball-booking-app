<?php

namespace Database\Factories;

use App\Models\Court;
use App\Models\OpenPlaySession;
use App\Models\UmpireAssignment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UmpireAssignment>
 */
class UmpireAssignmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'event_type' => UmpireAssignment::EVENT_OPEN_PLAY,
            'event_id' => OpenPlaySession::factory(),
            'court_id' => Court::factory(),
            'user_id' => User::factory(),
            'assigned_by' => User::factory(),
            'status' => UmpireAssignment::STATUS_ACTIVE,
            'started_at' => now(),
        ];
    }

    public function ended(string $reason = UmpireAssignment::ENDED_REMOVED): static
    {
        return $this->state(fn () => [
            'status' => UmpireAssignment::STATUS_ENDED,
            'end_reason' => $reason,
            'ended_at' => now(),
        ]);
    }
}
