<?php

namespace Database\Factories;

use App\Enums\ParticipantState;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OpenPlayParticipant>
 */
class OpenPlayParticipantFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'open_play_session_id' => OpenPlaySession::factory(),
            'user_id' => User::factory(),
            'status' => 'registered',
            'participant_state' => ParticipantState::Registered->value,
            'fee_due' => 0,
            'fee_status' => 'free',
            'is_member' => false,
            'games_played' => 0,
            'consecutive_sits' => 0,
            'unique_partners_count' => 0,
            'unique_opponents_count' => 0,
        ];
    }

    /**
     * Indicate the participant is checked in.
     */
    public function checkedIn(): static
    {
        return $this->state(fn () => [
            'status' => 'checked_in',
            'participant_state' => ParticipantState::CheckedIn->value,
            'check_in_status' => 'checked_in',
            'checked_in_at' => now(),
        ]);
    }

    /**
     * Indicate the participant is in the waiting queue.
     */
    public function waiting(): static
    {
        return $this->state(fn () => [
            'status' => 'checked_in',
            'participant_state' => ParticipantState::Waiting->value,
            'queue_state' => 'waiting',
            'check_in_status' => 'checked_in',
            'checked_in_at' => now(),
            'queue_since' => now(),
        ]);
    }

    /**
     * Indicate the participant is playing.
     */
    public function playing(): static
    {
        return $this->state(fn () => [
            'status' => 'checked_in',
            'participant_state' => ParticipantState::Playing->value,
            'queue_state' => 'playing',
            'check_in_status' => 'checked_in',
            'checked_in_at' => now(),
        ]);
    }

    /**
     * Indicate the participant is resting.
     */
    public function resting(): static
    {
        return $this->state(fn () => [
            'status' => 'checked_in',
            'participant_state' => ParticipantState::Resting->value,
            'queue_state' => 'resting',
            'check_in_status' => 'checked_in',
            'checked_in_at' => now(),
        ]);
    }

    /**
     * Indicate the participant is waitlisted.
     */
    public function waitlisted(int $position = 1): static
    {
        return $this->state(fn () => [
            'status' => 'waitlisted',
            'participant_state' => ParticipantState::Waitlisted->value,
            'waitlist_position' => $position,
        ]);
    }
}
