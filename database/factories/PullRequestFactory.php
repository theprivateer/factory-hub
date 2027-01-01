<?php

namespace Database\Factories;

use App\Enums\PullRequestState;
use App\Models\PullRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Makes open pull requests of a made-up repository, linked to no issue.
 *
 * @extends Factory<PullRequest>
 */
class PullRequestFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $number = fake()->unique()->numberBetween(1, 10_000);

        return [
            'repository_id' => 1001,
            'repository_name' => 'example/demo',
            'number' => $number,
            'title' => fake()->sentence(),
            'url' => "https://github.example.com/example/demo/pull/{$number}",
            'state' => PullRequestState::Open,
            'pull_request_updated_at' => now(),
        ];
    }
}
