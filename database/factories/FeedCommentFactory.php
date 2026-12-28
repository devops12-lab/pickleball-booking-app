<?php

namespace Database\Factories;

use App\Models\FeedComment;
use App\Models\FeedPost;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FeedComment>
 */
class FeedCommentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'feed_post_id' => FeedPost::factory(),
            'user_id' => User::factory(),
            'body' => fake()->sentence(),
            'status' => 'visible',
        ];
    }
}
