<?php

namespace Database\Factories;

use App\Models\Label;
use App\Models\LabelGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Label>
 */
class LabelFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->word().' label',
            'colour' => fake()->hexColor(),
            'description' => fake()->sentence(),
            'label_group_id' => null,
        ];
    }

    /**
     * Indicate that the label sits in a group.
     */
    public function inGroup(LabelGroup $group): static
    {
        return $this->state(fn (array $attributes) => ['label_group_id' => $group->id]);
    }

    /**
     * Indicate that the label has been retired.
     */
    public function retired(): static
    {
        return $this->state(fn (array $attributes) => ['retired_at' => now()]);
    }
}
