<?php

namespace Database\Factories;

use App\Models\Task;
use App\Models\Timer;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Timer>
 */
class TimerFactory extends Factory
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
            'started_at' => now()->subMinutes(30),
            'description' => null,
            'billable' => true,
        ];
    }
}
