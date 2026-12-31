<?php

namespace Database\Factories;

use App\Models\GitHubDelivery;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Makes deliveries of an opened pull request that haven't been handled. It queues no job.
 *
 * @extends Factory<GitHubDelivery>
 */
class GitHubDeliveryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $number = fake()->numberBetween(1, 10_000);

        return [
            'delivery_id' => (string) Str::uuid(),
            'action' => 'opened',
            'repository_id' => 1001,
            'repository_name' => 'example/demo',
            'number' => $number,
            'title' => fake()->sentence(),
            'body' => fake()->paragraph(),
            'url' => "https://github.example.com/example/demo/pull/{$number}",
            'head_branch' => 'feature/'.fake()->slug(3),
            'state' => 'open',
            'draft' => false,
            'merged' => false,
            'pull_request_updated_at' => now(),
            'handled_at' => null,
        ];
    }

    /**
     * Indicate that the delivery has been handled.
     */
    public function handled(): static
    {
        return $this->state(fn (array $attributes) => ['handled_at' => now()]);
    }
}
