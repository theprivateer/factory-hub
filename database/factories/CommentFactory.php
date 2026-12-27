<?php

namespace Database\Factories;

use App\Contracts\Actor;
use App\Models\Comment;
use App\Models\Issue;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Makes comments without updating their issues' `updated_at`; AddComment does that.
 *
 * @extends Factory<Comment>
 */
class CommentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'issue_id' => Issue::factory(),
            'body' => fake()->paragraph(),
            'actor_type' => 'user',
            'actor_id' => User::factory(),
        ];
    }

    /**
     * Indicate who wrote the comment: a person or a program.
     */
    public function by(Actor $actor): static
    {
        return $this->state(fn (array $attributes) => [
            'actor_type' => $actor->getMorphClass(),
            'actor_id' => $actor->getKey(),
        ]);
    }
}
