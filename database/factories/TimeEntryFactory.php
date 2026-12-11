<?php

namespace Database\Factories;

use App\Actions\Time\UserTime;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TimeEntry>
 */
class TimeEntryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->subcontractor(),
            'task_id' => Task::factory(),
            'project_id' => fn (array $attributes) => Task::withTrashed()->whereKey($attributes['task_id'])->value('project_id'),
            'spent_on' => fn (array $attributes) => UserTime::today(User::query()->whereKey($attributes['user_id'])->firstOrFail()),
            'minutes' => fake()->numberBetween(15, 240),
            'started_at' => null,
            'ended_at' => null,
            'description' => fake()->sentence(),
            'billable' => true,
        ];
    }

    /**
     * Indicate that the time is not billable.
     */
    public function nonBillable(): static
    {
        return $this->state(fn (array $attributes) => [
            'billable' => false,
        ]);
    }
}
