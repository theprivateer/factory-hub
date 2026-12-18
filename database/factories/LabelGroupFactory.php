<?php

namespace Database\Factories;

use App\Enums\LabelGroupType;
use App\Models\LabelGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LabelGroup>
 */
class LabelGroupFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->word().' group',
            'type' => LabelGroupType::PickAny,
            'colour' => fake()->hexColor(),
            'description' => fake()->sentence(),
        ];
    }

    /**
     * Indicate that an issue gets at most one label from the group.
     */
    public function pickOne(): static
    {
        return $this->state(fn (array $attributes) => ['type' => LabelGroupType::PickOne]);
    }

    /**
     * Indicate that an issue can get any number of labels from the group.
     */
    public function pickAny(): static
    {
        return $this->state(fn (array $attributes) => ['type' => LabelGroupType::PickAny]);
    }
}
