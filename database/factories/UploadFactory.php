<?php

namespace Database\Factories;

use App\Contracts\Actor;
use App\Models\Upload;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Makes finished uploads. It puts no file on the disk.
 *
 * @extends Factory<Upload>
 */
class UploadFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $id = (string) Str::uuid7();

        return [
            'id' => $id,
            'actor_type' => 'user',
            'actor_id' => User::factory(),
            'name' => fake()->word().'.png',
            'mime_type' => 'image/png',
            'size' => fake()->numberBetween(1, 10_000),
            'sha256' => hash('sha256', $id),
            'path' => "uploads/{$id}.png",
            'expires_at' => now()->addMinutes(Upload::URL_MINUTES),
            'finished_at' => now(),
        ];
    }

    /**
     * Indicate that the upload has been started and not finished.
     */
    public function unfinished(): static
    {
        return $this->state(fn (array $attributes) => ['finished_at' => null]);
    }

    /**
     * Indicate who uploaded the file: a person or a program.
     */
    public function by(Actor $actor): static
    {
        return $this->state(fn (array $attributes) => [
            'actor_type' => $actor->getMorphClass(),
            'actor_id' => $actor->getKey(),
        ]);
    }
}
