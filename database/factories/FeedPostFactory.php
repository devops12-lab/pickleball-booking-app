<?php

namespace Database\Factories;

use App\Models\FeedPost;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FeedPost>
 */
class FeedPostFactory extends Factory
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
            'author_type' => 'user',
            'author_id' => fn (array $attributes) => $attributes['user_id'],
            'category' => 'community',
            'body' => fake()->sentence(),
            'visibility' => 'public',
            'status' => 'published',
            'published_at' => now(),
        ];
    }

    /**
     * Indicate the post speaks for a venue.
     */
    public function forVenue(Tenant $venue): static
    {
        return $this->state(fn () => [
            'author_type' => 'venue',
            'author_id' => $venue->id,
            'venue_id' => $venue->id,
            'category' => 'court_ad',
        ]);
    }

    /**
     * Indicate CourtFlex wrote the post, as administrators do now.
     */
    public function platform(): static
    {
        return $this->state(fn () => [
            'author_type' => 'platform',
            'author_id' => 0,
            'category' => 'announcement',
            'title' => fake()->sentence(4),
        ]);
    }

    /**
     * Indicate the post was hidden by a moderator.
     */
    public function hidden(): static
    {
        return $this->state(fn () => ['status' => 'hidden', 'hidden_reason' => 'Off topic.']);
    }
}
