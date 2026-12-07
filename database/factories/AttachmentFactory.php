<?php

namespace Database\Factories;

use App\Enums\AttachmentAudience;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Attachment>
 */
class AttachmentFactory extends Factory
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
            'comment_id' => null,
            'audience' => AttachmentAudience::Client,
            'disk' => 'attachments',
            'path' => 'tasks/'.Str::ulid()->toString(),
            'original_name' => fake()->word().'.pdf',
            'mime_type' => 'application/pdf',
            'size' => fake()->numberBetween(1_000, 5_000_000),
            'checksum_sha256' => hash('sha256', Str::random(32)),
            'uploader_id' => User::factory()->admin(),
        ];
    }

    /**
     * Indicate the side or sides that may see the file.
     */
    public function forAudience(AttachmentAudience $audience): static
    {
        return $this->state(fn (array $attributes) => [
            'audience' => $audience,
        ]);
    }

    /**
     * Indicate that the file is a project file: it belongs to the project directly, not to a task.
     */
    public function projectFile(Project $project, ?string $folder = null): static
    {
        return $this->state(fn (array $attributes) => [
            'project_id' => $project->id,
            'task_id' => null,
            'comment_id' => null,
            'folder' => $folder,
            'path' => 'projects/'.$project->id.'/'.Str::ulid()->toString(),
        ]);
    }

    /**
     * Indicate that the file was posted with the given comment, taking the comment's side.
     */
    public function forComment(Comment $comment): static
    {
        return $this->state(fn (array $attributes) => [
            'task_id' => $comment->task_id,
            'comment_id' => $comment->id,
            'audience' => AttachmentAudience::forSide($comment->side),
        ]);
    }
}
