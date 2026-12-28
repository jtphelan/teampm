<?php

namespace Database\Factories;

use App\Enums\ActivityType;
use App\Enums\AttachmentAudience;
use App\Models\Activity;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Raw activity rows, for volume and edge cases. Record real activity through App\Actions\Activity\RecordActivity,
 * which decides each type's audience and properties.
 *
 * @extends Factory<Activity>
 */
class ActivityFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'task_id' => Task::factory(),
            'project_id' => fn (array $attributes) => Task::withTrashed()->whereKey($attributes['task_id'])->value('project_id'),
            'actor_id' => User::factory()->admin(),
            'type' => ActivityType::TaskCreated,
            'audience' => AttachmentAudience::Both,
            'properties' => null,
        ];
    }

    /**
     * Indicate that the activity is about the given task.
     */
    public function forTask(Task $task): static
    {
        return $this->state(fn (array $attributes) => [
            'task_id' => $task->getKey(),
            'project_id' => $task->project_id,
        ]);
    }

    /**
     * Indicate the activity's type, audience and properties.
     *
     * @param  array<string, mixed>|null  $properties
     */
    public function ofType(ActivityType $type, AttachmentAudience $audience = AttachmentAudience::Both, ?array $properties = null): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => $type,
            'audience' => $audience,
            'properties' => $properties,
        ]);
    }
}
