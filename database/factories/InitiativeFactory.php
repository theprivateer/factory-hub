<?php

namespace Database\Factories;

use App\Enums\InitiativeStatus;
use App\Models\Initiative;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Initiative>
 */
class InitiativeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'name' => fake()->unique()->words(3, true),
            'summary' => fake()->sentence(),
            'status' => InitiativeStatus::Backlog,
            'description' => fake()->paragraph(),
        ];
    }

    /**
     * Indicate that the initiative belongs to a project.
     */
    public function inProject(Project $project): static
    {
        return $this->state(fn (array $attributes) => ['project_id' => $project->id]);
    }

    /**
     * Indicate the initiative's status.
     */
    public function withStatus(InitiativeStatus $status): static
    {
        return $this->state(fn (array $attributes) => ['status' => $status]);
    }
}
