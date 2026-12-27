<?php

namespace Database\Factories;

use App\Contracts\Actor;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Issues take their numbers from the project's counter, as CreateIssue's do, so the two never clash.
 *
 * It makes no status changes and no description versions (so their current version number is 0). Use CreateIssue where
 * the history matters.
 *
 * @extends Factory<Issue>
 */
class IssueFactory extends Factory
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
            'number' => fn (array $attributes): int => Project::query()->whereKey($attributes['project_id'])->firstOrFail()->allocateIssueNumber(),
            'title' => fake()->sentence(),
            'description' => fake()->paragraph(),
            'status' => IssueStatus::Triage,
            'priority' => IssuePriority::None,
            'reporter_id' => User::factory(),
            'actor_type' => 'user',
            'actor_id' => User::factory(),
        ];
    }

    /**
     * Indicate that the issue is in a project.
     */
    public function inProject(Project $project): static
    {
        return $this->state(fn (array $attributes) => ['project_id' => $project->id]);
    }

    /**
     * Indicate who made the issue: a person or a program.
     */
    public function by(Actor $actor): static
    {
        return $this->state(fn (array $attributes) => [
            'actor_type' => $actor->getMorphClass(),
            'actor_id' => $actor->getKey(),
        ]);
    }

    /**
     * Indicate the issue's status, without a status change.
     */
    public function withStatus(IssueStatus $status): static
    {
        return $this->state(fn (array $attributes) => ['status' => $status]);
    }
}
