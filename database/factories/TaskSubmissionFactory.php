<?php

namespace Database\Factories;

use App\Enums\SubmissionSource;
use App\Models\Project;
use App\Models\TaskSubmission;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TaskSubmission>
 */
class TaskSubmissionFactory extends Factory
{
    /**
     * Define the model's default state: a submission waiting for its emailed link to be confirmed.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'source' => SubmissionSource::Form,
            'email' => fake()->unique()->safeEmail(),
            'name' => fake()->name(),
            'title' => rtrim(fake()->sentence(4), '.'),
            'description' => '<p>'.fake()->sentence().'</p>',
            'files' => null,
            'token_hash' => hash('sha256', Str::random(64)),
            'expires_at' => now()->addHours(48),
            'confirmed_at' => null,
            'task_id' => null,
            'ip_address' => fake()->ipv4(),
        ];
    }

    /**
     * Indicate that the submission came through the API.
     */
    public function fromApi(): static
    {
        return $this->state(fn (array $attributes) => [
            'source' => SubmissionSource::Api,
        ]);
    }

    /**
     * Indicate that the submission has been confirmed.
     */
    public function confirmed(): static
    {
        return $this->state(fn (array $attributes) => [
            'confirmed_at' => now(),
            'token_hash' => null,
        ]);
    }

    /**
     * Indicate that the submission's confirmation link has expired.
     */
    public function expired(): static
    {
        return $this->state(fn (array $attributes) => [
            'expires_at' => now()->subHour(),
        ]);
    }
}
