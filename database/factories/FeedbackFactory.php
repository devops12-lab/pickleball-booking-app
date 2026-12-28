<?php

namespace Database\Factories;

use App\Models\Feedback;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Feedback>
 */
class FeedbackFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'submitter_role' => 'player',
            'category' => 'general',
            'subject' => fake()->sentence(4),
            'message' => fake()->paragraph(),
            'rating' => fake()->numberBetween(1, 5),
            'status' => 'new',
            'priority' => 'normal',
            'platform' => 'web',
        ];
    }

    /**
     * Indicate an Admin resolved it.
     */
    public function resolved(): static
    {
        return $this->state(fn () => ['status' => 'resolved', 'resolved_at' => now()]);
    }
}
