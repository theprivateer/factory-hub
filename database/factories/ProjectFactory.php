<?php

namespace Database\Factories;

use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'key' => fake()->unique()->regexify('[A-Z][A-Z0-9]{1,4}'),
        ];
    }

    /**
     * Indicate that issue numbers have been given out in the project, which locks its key.
     */
    public function withIssues(): static
    {
        return $this->state(fn (array $attributes) => [
            'last_issue_number' => 3,
        ]);
    }
}
