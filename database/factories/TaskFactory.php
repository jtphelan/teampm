<?php

namespace Database\Factories;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Task>
 */
class TaskFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'task_list_id' => TaskList::factory(),
            'project_id' => fn (array $attributes) => TaskList::query()->whereKey($attributes['task_list_id'])->value('project_id'),
            'title' => rtrim(fake()->sentence(4), '.'),
            'client_description' => '<p>'.fake()->sentence().'</p>',
            'subcontractor_description' => '<p>'.fake()->sentence().'</p>',
            'status' => TaskStatus::NotStarted,
            'priority' => TaskPriority::Medium,
            'due_on' => null,
            'estimated_minutes' => null,
            'hidden_from_clients' => false,
            'hidden_from_subcontractors' => false,
            'position' => 0,
            'creator_id' => User::factory()->admin(),
            'completed_at' => null,
        ];
    }

    /**
     * Indicate that the task is hidden from clients.
     */
    public function hiddenFromClients(): static
    {
        return $this->state(fn (array $attributes) => [
            'hidden_from_clients' => true,
        ]);
    }

    /**
     * Indicate that the task is hidden from subcontractors.
     */
    public function hiddenFromSubcontractors(): static
    {
        return $this->state(fn (array $attributes) => [
            'hidden_from_subcontractors' => true,
        ]);
    }

    /**
     * Indicate that work on the task has started.
     */
    public function inProgress(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => TaskStatus::InProgress,
        ]);
    }

    /**
     * Indicate that the task is awaiting quality assurance.
     */
    public function inQualityAssurance(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => TaskStatus::QualityAssurance,
        ]);
    }

    /**
     * Indicate that the task has been completed.
     */
    public function completed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => TaskStatus::Completed,
            'completed_at' => now(),
        ]);
    }

    /**
     * Indicate the task's priority.
     */
    public function priority(TaskPriority $priority): static
    {
        return $this->state(fn (array $attributes) => [
            'priority' => $priority,
        ]);
    }
}
