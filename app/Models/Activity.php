<?php

namespace App\Models;

use App\Enums\ActivityType;
use App\Enums\AttachmentAudience;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use Carbon\CarbonImmutable;
use Database\Factories\ActivityFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;

/**
 * One thing that happened in a project, recorded by App\Actions\Activity\RecordActivity. An activity points at the
 * records it is about and is only visible to someone who may see its audience and every one of those records, as they
 * are now: titles, names and excerpts are always read from the live records, never stored here.
 *
 * @property int $id
 * @property int $project_id
 * @property int $actor_id
 * @property ActivityType $type
 * @property AttachmentAudience $audience
 * @property int|null $task_id
 * @property int|null $comment_id
 * @property int|null $notebook_id
 * @property int|null $assignee_id
 * @property int|null $task_list_id
 * @property int|null $attachment_id
 * @property int|null $time_entry_id
 * @property array<string, mixed>|null $properties
 * @property Carbon $created_at
 * @property-read Project $project
 * @property-read User $actor
 * @property-read User|null $assignee
 * @property-read Task|null $task
 * @property-read TaskList|null $taskList
 * @property-read Comment|null $comment
 * @property-read Attachment|null $attachment
 * @property-read Notebook|null $notebook
 * @property-read TimeEntry|null $timeEntry
 */
class Activity extends Model
{
    /** @use HasFactory<ActivityFactory> */
    use HasFactory;

    /**
     * Activities are never updated.
     */
    public const UPDATED_AT = null;

    /**
     * The columns pointing at the records an activity is about, each with the relation that loads it.
     *
     * @var array<string, string>
     */
    public const array REFERENCES = [
        'task_id' => 'task',
        'task_list_id' => 'taskList',
        'comment_id' => 'comment',
        'attachment_id' => 'attachment',
        'notebook_id' => 'notebook',
        'time_entry_id' => 'timeEntry',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ActivityType::class,
            'audience' => AttachmentAudience::class,
            'properties' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * The person who did it.
     *
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * The person assigned or unassigned, for assignment activities.
     *
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    /**
     * The task, trashed or not: admins keep seeing a deleted task's history.
     *
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class)->withTrashed();
    }

    /**
     * The list the activity is about, or the list a task was moved to.
     *
     * @return BelongsTo<TaskList, $this>
     */
    public function taskList(): BelongsTo
    {
        return $this->belongsTo(TaskList::class);
    }

    /**
     * @return BelongsTo<Comment, $this>
     */
    public function comment(): BelongsTo
    {
        return $this->belongsTo(Comment::class);
    }

    /**
     * @return BelongsTo<Attachment, $this>
     */
    public function attachment(): BelongsTo
    {
        return $this->belongsTo(Attachment::class);
    }

    /**
     * @return BelongsTo<Notebook, $this>
     */
    public function notebook(): BelongsTo
    {
        return $this->belongsTo(Notebook::class);
    }

    /**
     * @return BelongsTo<TimeEntry, $this>
     */
    public function timeEntry(): BelongsTo
    {
        return $this->belongsTo(TimeEntry::class);
    }

    /**
     * The previous and new status of a status change, or the status a task was reopened to.
     *
     * @return array{from: TaskStatus|null, to: TaskStatus|null}
     */
    public function statusChange(): array
    {
        return [
            'from' => TaskStatus::tryFrom($this->stringProperty('from') ?? ''),
            'to' => TaskStatus::tryFrom($this->stringProperty('to') ?? ''),
        ];
    }

    /**
     * @return array{from: TaskPriority|null, to: TaskPriority|null}
     */
    public function priorityChange(): array
    {
        return [
            'from' => TaskPriority::tryFrom($this->intProperty('from') ?? 0),
            'to' => TaskPriority::tryFrom($this->intProperty('to') ?? 0),
        ];
    }

    /**
     * @return array{from: CarbonImmutable|null, to: CarbonImmutable|null}
     */
    public function dueDateChange(): array
    {
        $date = function (?string $value): ?CarbonImmutable {
            $parsed = $value === null ? false : CarbonImmutable::createFromFormat('!Y-m-d', $value);

            return $parsed instanceof CarbonImmutable ? $parsed : null;
        };

        return ['from' => $date($this->stringProperty('from')), 'to' => $date($this->stringProperty('to'))];
    }

    /**
     * The previous and new estimate, in minutes.
     *
     * @return array{from: int|null, to: int|null}
     */
    public function estimateChange(): array
    {
        return ['from' => $this->intProperty('from'), 'to' => $this->intProperty('to')];
    }

    /**
     * The hidden flags a visibility change set, keyed by column (hidden_from_clients, hidden_from_subcontractors).
     *
     * @return array<string, bool>
     */
    public function hiddenChanges(): array
    {
        $changes = [];

        foreach (['hidden_from_clients', 'hidden_from_subcontractors'] as $flag) {
            $value = $this->properties[$flag] ?? null;

            if (is_bool($value)) {
                $changes[$flag] = $value;
            }
        }

        return $changes;
    }

    /**
     * The ids of the tags added or removed by a tag change.
     *
     * @param  'added'|'removed'  $key
     * @return list<int>
     */
    public function tagIds(string $key): array
    {
        $ids = $this->properties[$key] ?? [];

        return is_array($ids) ? array_values(array_map(intval(...), array_filter($ids, is_numeric(...)))) : [];
    }

    /**
     * Limit the query to activities the user may see: in a project they may view, for an audience they belong to, and
     * about records they may all view now (each through its own visibleTo scope). Admins also keep the history of
     * trashed tasks, which nobody else sees.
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

        $query
            ->whereIn($query->qualifyColumn('project_id'), Project::query()->visibleTo($user)->select('projects.id'))
            ->whereIn(
                $query->qualifyColumn('audience'),
                array_map(fn (AttachmentAudience $audience): string => $audience->value, AttachmentAudience::visibleTo($user)),
            );

        if (! $user->isAdmin()) {
            $this->whereNullOrIn($query, 'task_id', Task::query()->visibleTo($user)->select('tasks.id')->toBase());
        }

        $this->whereNullOrIn($query, 'task_list_id', TaskList::query()->visibleTo($user)->select('task_lists.id')->toBase());
        $this->whereNullOrIn($query, 'comment_id', Comment::query()->visibleTo($user)->select('comments.id')->toBase());
        $this->whereNullOrIn($query, 'attachment_id', Attachment::query()->visibleTo($user)->select('attachments.id')->toBase());
        $this->whereNullOrIn($query, 'notebook_id', Notebook::query()->visibleTo($user)->select('notebooks.id')->toBase());
        $this->whereNullOrIn($query, 'time_entry_id', TimeEntry::query()->visibleTo($user)->select('time_entries.id')->toBase());
    }

    /**
     * @param  Builder<self>  $query
     */
    private function whereNullOrIn(Builder $query, string $column, QueryBuilder $ids): void
    {
        $column = $query->qualifyColumn($column);

        $query->where(fn (Builder $references) => $references->whereNull($column)->orWhereIn($column, $ids));
    }

    private function stringProperty(string $key): ?string
    {
        $value = $this->properties[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    private function intProperty(string $key): ?int
    {
        $value = $this->properties[$key] ?? null;

        return is_int($value) ? $value : null;
    }
}
