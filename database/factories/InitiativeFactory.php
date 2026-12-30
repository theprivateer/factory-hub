<?php

namespace Database\Factories;

use App\Contracts\Actor;
use App\Enums\InitiativeStatus;
use App\Models\Initiative;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An initiative with no actor and no description versions, as one from before Hub kept them would be without its version
 * 1. Use CreateInitiative where the history matters.
 *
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
     * Indicate who made the initiative: a person or a program.
     */
    public function by(Actor $actor): static
    {
        return $this->state(fn (array $attributes) => [
            'actor_type' => $actor->getMorphClass(),
            'actor_id' => $actor->getKey(),
        ]);
    }

    /**
     * Indicate the initiative's status, without a change.
     */
    public function withStatus(InitiativeStatus $status): static
    {
        return $this->state(fn (array $attributes) => ['status' => $status]);
    }
}
