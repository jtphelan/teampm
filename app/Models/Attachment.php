<?php

namespace App\Models;

use App\Enums\AttachmentAudience;
use Database\Factories\AttachmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property int $id
 * @property int $project_id
 * @property int|null $task_id
 * @property int|null $comment_id
 * @property string|null $folder
 * @property AttachmentAudience $audience
 * @property string $disk
 * @property string $path
 * @property string $original_name
 * @property string $mime_type
 * @property int $size
 * @property string|null $checksum_sha256
 * @property int $uploader_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Project $project
 * @property-read Task|null $task
 * @property-read Comment|null $comment
 * @property-read User $uploader
 */
#[Fillable(['disk', 'path', 'original_name', 'mime_type', 'size', 'checksum_sha256'])]
class Attachment extends Model
{
    /** @use HasFactory<AttachmentFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'audience' => AttachmentAudience::class,
            'size' => 'integer',
        ];
    }

    /**
     * Keep the file's project in step with its task. Project files have no task and name their project directly.
     */
    protected static function booted(): void
    {
        static::saving(function (Attachment $attachment): void {
            $attachment->ensureProjectMatchesTask();
        });
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /**
     * @return BelongsTo<Comment, $this>
     */
    public function comment(): BelongsTo
    {
        return $this->belongsTo(Comment::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploader_id');
    }

    /**
     * Whether this is a project file rather than a file on a task.
     */
    public function isProjectFile(): bool
    {
        return $this->task_id === null;
    }

    /**
     * Limit the query to files the user may view, with an audience the user belongs to: files on tasks the user may
     * view, and project files in projects the user may view.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        if (! $user->isActive()) {
            $query->whereRaw('1 = 0');

            return;
        }

        $taskColumn = $query->qualifyColumn('task_id');
        $projectColumn = $query->qualifyColumn('project_id');

        $query
            ->where(fn (Builder $files) => $files
                ->whereIn($taskColumn, Task::query()->visibleTo($user)->select('tasks.id'))
                ->orWhere(fn (Builder $projectFiles) => $projectFiles
                    ->whereNull($taskColumn)
                    ->whereIn($projectColumn, Project::query()->visibleTo($user)->select('projects.id'))))
            ->whereIn(
                $query->qualifyColumn('audience'),
                array_map(fn (AttachmentAudience $audience): string => $audience->value, AttachmentAudience::visibleTo($user)),
            );
    }

    /**
     * Fill the project from the task, and refuse a project that doesn't match it. A project file must name its project.
     *
     * @throws LogicException when the project is missing or contradicts the task's
     */
    protected function ensureProjectMatchesTask(): void
    {
        if ($this->exists && ! $this->isDirty(['project_id', 'task_id'])) {
            return;
        }

        if ($this->getAttribute('task_id') === null) {
            if ($this->getAttribute('project_id') === null) {
                throw new LogicException('A project file must belong to a project.');
            }

            return;
        }

        $loadedTask = $this->relationLoaded('task') ? $this->getRelation('task') : null;

        $taskProjectId = $loadedTask instanceof Task && $loadedTask->getKey() === $this->getAttribute('task_id')
            ? $loadedTask->project_id
            : Task::withTrashed()->whereKey($this->getAttribute('task_id'))->value('project_id');

        if ($taskProjectId === null) {
            throw new LogicException('A file must belong to an existing task.');
        }

        if ($this->getAttribute('project_id') === null) {
            $this->setAttribute('project_id', (int) $taskProjectId);

            return;
        }

        if ((int) $this->getAttribute('project_id') !== (int) $taskProjectId) {
            throw new LogicException("File project [{$this->getAttribute('project_id')}] does not match its task's project [{$taskProjectId}].");
        }
    }
}
