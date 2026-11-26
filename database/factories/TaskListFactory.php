<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\TaskList;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaskList>
 */
class TaskListFactory extends Factory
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
            'name' => fake()->words(2, true),
            'description' => null,
            'position' => 0,
            'hidden_from_clients' => false,
            'hidden_from_subcontractors' => false,
        ];
    }

    /**
     * Indicate that the list is hidden from clients.
     */
    public function hiddenFromClients(): static
    {
        return $this->state(fn (array $attributes) => [
            'hidden_from_clients' => true,
        ]);
    }

    /**
     * Indicate that the list is hidden from subcontractors.
     */
    public function hiddenFromSubcontractors(): static
    {
        return $this->state(fn (array $attributes) => [
            'hidden_from_subcontractors' => true,
        ]);
    }
}
