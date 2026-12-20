<?php

namespace Database\Factories;

use App\Models\Court;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlaySession;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OpenPlayCourtAllocation>
 */
class OpenPlayCourtAllocationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'open_play_session_id' => OpenPlaySession::factory(),
            'court_id' => Court::factory(),
            'status' => 'available',
            'version' => 1,
        ];
    }

    public function reserved(): static
    {
        return $this->state(fn () => [
            'status' => 'reserved',
            'reserved_at' => now(),
        ]);
    }

    public function inPlay(): static
    {
        return $this->state(fn () => [
            'status' => 'in_play',
            'assigned_at' => now(),
        ]);
    }
}
