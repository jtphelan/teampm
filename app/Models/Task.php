<?php

namespace App\Models;

use App\Enums\Side;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property int $id
 * @property int $project_id
 * @property int $task_list_id
 * @property string $title
 * @property string|null $client_description
 * @property string|null $subcontractor_description
 * @property TaskStatus $status
 * @property TaskPriority $priority
 * @property Carbon|null $due_on
 * @property int|null $estimated_minutes
 * @property bool $hidden_from_clients
 * @property bool $hidden_from_subcontractors
 * @property int $position
 * @property int $creator_id
 * @property Carbon|null $completed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Project $project
 * @property-read TaskList $taskList
 * @property-read User $creator
 * @property-read Collection<int, User> $assignees
 * @property-read Collection<int, Tag> $tags
 * @property-read Collection<int, Comment> $comments
 * @property-read Collection<int, Attachment> $attachments
 * @property-read Collection<int, TimeEntry> $timeEntries
 */
#[Fillable([
    'task_list_id',
    'title',
    'client_description',
    'subcontractor_description',
    'status',
    'priority',
    'due_on',
    'estimated_minutes',
    'hidden_from_clients',
    'hidden_from_subcontractors',
    'position',
])]
class Task extends Model
{
    /** @use HasFactory<TaskFactory> */
    use HasFactory, SoftDeletes;

    /**
     * The model's default values for attributes, mirroring the database defaults.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'not_started',
        'priority' => 2,
        'hidden_from_clients' => false,
        'hidden_from_subcontractors' => false,
        'position' => 0,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => TaskStatus::class,
            'priority' => TaskPriority::class,
            'due_on' => 'date',
            'estimated_minutes' => 'integer',
            'hidden_from_clients' => 'boolean',
            'hidden_from_subcontractors' => 'boolean',
            'position' => 'integer',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * Keep the task's project in step with its task list.
     */
    protected static function booted(): void
    {
        static::saving(function (Task $task): void {
            $task->ensureProjectMatchesTaskList();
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
     * @return BelongsTo<TaskList, $this>
     */
    public function taskList(): BelongsTo
    {
        return $this->belongsTo(TaskList::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function assignees(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    /**
     * @return BelongsToMany<Tag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }

    /**
     * @return HasMany<Comment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    /**
     * @return HasMany<Attachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }

    /**
     * @return HasMany<TimeEntry, $this>
     */
    public function timeEntries(): HasMany
    {
        return $this->hasMany(TimeEntry::class);
    }

    /**
     * The description shown on the given side.
     */
    public function descriptionFor(Side $side): ?string
    {
        return match ($side) {
            Side::Client => $this->client_description,
            Side::Subcontractor => $this->subcontractor_description,
        };
    }

    /**
     * Whether the task is still open after its due date, judged by the viewer's own calendar day.
     */
    public function isOverdueFor(User $viewer): bool
    {
        return $this->status !== TaskStatus::Completed
            && $this->due_on !== null
            && $this->due_on->toDateString() < now($viewer->timezone)->toDateString();
    }

    /**
     * Limit the query to tasks the user may view: admins (who have no hidden flag) see every task,
     * everyone else sees tasks in their projects where neither the task nor its list is hidden from their user type.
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

        $hiddenFlag = $user->type->hiddenFlagColumn();

        if ($hiddenFlag === null) {
            return;
        }

        $query
            ->whereIn($query->qualifyColumn('project_id'), Project::query()->visibleTo($user)->select('projects.id'))
            ->where($query->qualifyColumn($hiddenFlag), false)
            ->whereIn(
                $query->qualifyColumn('task_list_id'),
                TaskList::query()->where('task_lists.'.$hiddenFlag, false)->select('task_lists.id'),
            );
    }

    /**
     * Fill the project from the task list when it is missing, and refuse a project that differs from the list's.
     *
     * @throws LogicException
     */
    protected function ensureProjectMatchesTaskList(): void
    {
        if ($this->exists && ! $this->isDirty(['project_id', 'task_list_id'])) {
            return;
        }

        $loadedList = $this->relationLoaded('taskList') ? $this->getRelation('taskList') : null;

        $listProjectId = $loadedList instanceof TaskList && $loadedList->getKey() === $this->getAttribute('task_list_id')
            ? $loadedList->project_id
            : TaskList::query()->whereKey($this->getAttribute('task_list_id'))->value('project_id');

        if ($listProjectId === null) {
            throw new LogicException('A task must belong to an existing task list.');
        }

        if ($this->getAttribute('project_id') === null) {
            $this->setAttribute('project_id', (int) $listProjectId);

            return;
        }

        if ((int) $this->getAttribute('project_id') !== (int) $listProjectId) {
            throw new LogicException("Task project [{$this->getAttribute('project_id')}] does not match its task list's project [{$listProjectId}].");
        }
    }
}
