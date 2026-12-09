<?php

namespace App\Actions\Activity;

use App\Enums\ActivityType;
use App\Enums\AttachmentAudience;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Models\Activity;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Notebook;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\TimeEntry;
use App\Models\User;
use BackedEnum;
use DateTimeInterface;

/**
 * Records what happened in a project for its activity feed. The actions call it inside their own transaction, once
 * they have authorized and made the change, so an activity exists exactly when its change does. It never authorizes.
 *
 * This is the one place that decides each activity's audience and what it stores. Only scalars are stored (enum
 * values, dates, minutes, flags and ids), never titles, names, descriptions or anything else that could later be
 * changed, hidden or deleted: the feed reads those from the live records, through their visibleTo scopes.
 *
 * It reads foreign keys, never relations, so it works on models whose relations aren't loaded.
 */
class RecordActivity
{
    /**
     * The hidden flags, which only admins may see changing.
     *
     * @var list<string>
     */
    private const array HIDDEN_FLAGS = ['hidden_from_clients', 'hidden_from_subcontractors'];

    public function taskCreated(User $actor, Task $task): Activity
    {
        return $this->forTask(ActivityType::TaskCreated, AttachmentAudience::Both, $actor, $task);
    }

    /**
     * Record each change of an UpdateTask or MoveTask diff. Fields with no activity of their own are ignored.
     *
     * @param  array<string, array{from: mixed, to: mixed}>  $diff
     */
    public function taskChanged(User $actor, Task $task, array $diff): void
    {
        foreach ($diff as $field => $change) {
            match ($field) {
                'title' => $this->forTask(ActivityType::TaskRenamed, AttachmentAudience::Both, $actor, $task),
                'client_description' => $this->forTask(ActivityType::TaskDescriptionUpdated, AttachmentAudience::Client, $actor, $task),
                'subcontractor_description' => $this->forTask(ActivityType::TaskDescriptionUpdated, AttachmentAudience::Subcontractor, $actor, $task),
                'status' => $this->statusChanged($actor, $task, $change),
                'priority' => $this->forTask(ActivityType::TaskPriorityChanged, AttachmentAudience::Both, $actor, $task, properties: [
                    'from' => $this->scalar($change['from']),
                    'to' => $this->scalar($change['to']),
                ]),
                'due_on' => $this->forTask(ActivityType::TaskDueDateChanged, AttachmentAudience::Both, $actor, $task, properties: [
                    'from' => $this->date($change['from']),
                    'to' => $this->date($change['to']),
                ]),
                'estimated_minutes' => $this->forTask(ActivityType::TaskEstimateChanged, AttachmentAudience::Both, $actor, $task, properties: [
                    'from' => $this->minutes($change['from']),
                    'to' => $this->minutes($change['to']),
                ]),
                'task_list_id' => $this->forTask(ActivityType::TaskMoved, AttachmentAudience::Both, $actor, $task, [
                    'task_list_id' => $this->minutes($change['to']),
                ]),
                default => null,
            };
        }

        $flags = $this->hiddenFlags($diff);

        if ($flags !== []) {
            $this->forTask(ActivityType::TaskVisibilityChanged, AttachmentAudience::AdminsOnly, $actor, $task, properties: $flags);
        }
    }

    public function taskAssigned(User $actor, Task $task, User $assignee): Activity
    {
        return $this->forTask(ActivityType::TaskAssigned, $this->audienceOf($assignee), $actor, $task, ['assignee_id' => $assignee->getKey()]);
    }

    public function taskUnassigned(User $actor, Task $task, User $assignee): Activity
    {
        return $this->forTask(ActivityType::TaskUnassigned, $this->audienceOf($assignee), $actor, $task, ['assignee_id' => $assignee->getKey()]);
    }

    /**
     * Record the tags a sync added and removed, if any.
     *
     * @param  list<int>  $added
     * @param  list<int>  $removed
     */
    public function taskTagsChanged(User $actor, Task $task, array $added, array $removed): ?Activity
    {
        if ($added === [] && $removed === []) {
            return null;
        }

        return $this->forTask(ActivityType::TaskTagsChanged, AttachmentAudience::Both, $actor, $task, properties: [
            'added' => $added,
            'removed' => $removed,
        ]);
    }

    public function taskDeleted(User $actor, Task $task): Activity
    {
        return $this->forTask(ActivityType::TaskDeleted, AttachmentAudience::AdminsOnly, $actor, $task);
    }

    public function taskRestored(User $actor, Task $task): Activity
    {
        return $this->forTask(ActivityType::TaskRestored, AttachmentAudience::AdminsOnly, $actor, $task);
    }

    /**
     * Record a comment, by its author, for its side. Its files are part of it and get no activity of their own.
     */
    public function commentPosted(Comment $comment, Task $task): Activity
    {
        return $this->record(
            ActivityType::CommentPosted,
            AttachmentAudience::forSide($comment->side),
            $task->project_id,
            $comment->author_id,
            ['task_id' => $task->getKey(), 'comment_id' => $comment->getKey()],
        );
    }

    /**
     * Record a task or project file, by its uploader, for its audience. A comment's files are covered by the comment,
     * so they record nothing.
     */
    public function fileUploaded(Attachment $attachment): ?Activity
    {
        if ($attachment->comment_id !== null) {
            return null;
        }

        return $this->record(
            ActivityType::FileUploaded,
            $attachment->audience,
            $attachment->project_id,
            $attachment->uploader_id,
            ['task_id' => $attachment->task_id, 'attachment_id' => $attachment->getKey()],
        );
    }

    /**
     * Record time logged by the given user. Clients never see time, and subcontractors only their own entries
     * (TimeEntry::visibleTo); an admin's time is for admins only.
     */
    public function timeLogged(TimeEntry $entry, User $user): Activity
    {
        return $this->record(
            ActivityType::TimeLogged,
            $user->isSubcontractor() ? AttachmentAudience::Subcontractor : AttachmentAudience::AdminsOnly,
            $entry->project_id,
            $user->getKey(),
            ['task_id' => $entry->task_id, 'time_entry_id' => $entry->getKey()],
        );
    }

    public function notebookCreated(User $actor, Notebook $notebook): Activity
    {
        return $this->forNotebook(ActivityType::NotebookCreated, $actor, $notebook);
    }

    public function notebookUpdated(User $actor, Notebook $notebook): Activity
    {
        return $this->forNotebook(ActivityType::NotebookUpdated, $actor, $notebook);
    }

    public function taskListCreated(User $actor, TaskList $list): Activity
    {
        return $this->forTaskList(ActivityType::TaskListCreated, AttachmentAudience::Both, $actor, $list);
    }

    /**
     * Record an UpdateTaskList diff: a rename, and a change of hidden flags (admins only). Description changes are
     * not recorded.
     *
     * @param  array<string, array{from: mixed, to: mixed}>  $diff
     */
    public function taskListChanged(User $actor, TaskList $list, array $diff): void
    {
        if (array_key_exists('name', $diff)) {
            $this->forTaskList(ActivityType::TaskListRenamed, AttachmentAudience::Both, $actor, $list);
        }

        $flags = $this->hiddenFlags($diff);

        if ($flags !== []) {
            $this->forTaskList(ActivityType::TaskListVisibilityChanged, AttachmentAudience::AdminsOnly, $actor, $list, $flags);
        }
    }

    /**
     * A status change: completing and reopening a task are their own activities.
     *
     * @param  array{from: mixed, to: mixed}  $change
     */
    private function statusChanged(User $actor, Task $task, array $change): Activity
    {
        $from = TaskStatus::tryFrom((string) $this->scalar($change['from']));
        $to = TaskStatus::tryFrom((string) $this->scalar($change['to']));

        if ($to === TaskStatus::Completed) {
            return $this->forTask(ActivityType::TaskCompleted, AttachmentAudience::Both, $actor, $task);
        }

        if ($from === TaskStatus::Completed) {
            return $this->forTask(ActivityType::TaskReopened, AttachmentAudience::Both, $actor, $task, properties: ['to' => $to?->value]);
        }

        return $this->forTask(ActivityType::TaskStatusChanged, AttachmentAudience::Both, $actor, $task, properties: [
            'from' => $from?->value,
            'to' => $to?->value,
        ]);
    }

    /**
     * @param  array<string, int|null>  $references
     * @param  array<string, mixed>|null  $properties
     */
    private function forTask(ActivityType $type, AttachmentAudience $audience, User $actor, Task $task, array $references = [], ?array $properties = null): Activity
    {
        return $this->record($type, $audience, $task->project_id, $actor->getKey(), ['task_id' => $task->getKey(), ...$references], $properties);
    }

    private function forNotebook(ActivityType $type, User $actor, Notebook $notebook): Activity
    {
        return $this->record($type, $notebook->audience, $notebook->project_id, $actor->getKey(), ['notebook_id' => $notebook->getKey()]);
    }

    /**
     * @param  array<string, mixed>|null  $properties
     */
    private function forTaskList(ActivityType $type, AttachmentAudience $audience, User $actor, TaskList $list, ?array $properties = null): Activity
    {
        return $this->record($type, $audience, $list->project_id, $actor->getKey(), ['task_list_id' => $list->getKey()], $properties);
    }

    /**
     * @param  array<string, int|null>  $references
     * @param  array<string, mixed>|null  $properties
     */
    private function record(ActivityType $type, AttachmentAudience $audience, int $projectId, int $actorId, array $references, ?array $properties = null): Activity
    {
        $activity = new Activity;
        $activity->forceFill([
            ...array_intersect_key($references, Activity::REFERENCES + ['assignee_id' => true]),
            'project_id' => $projectId,
            'actor_id' => $actorId,
            'type' => $type,
            'audience' => $audience,
            'properties' => $properties,
        ]);
        $activity->save();

        return $activity;
    }

    /**
     * Who may see something happen to an assignee: the people who may see the assignee.
     */
    private function audienceOf(User $assignee): AttachmentAudience
    {
        return match ($assignee->type) {
            UserType::Admin => AttachmentAudience::Both,
            UserType::Client => AttachmentAudience::Client,
            UserType::Subcontractor => AttachmentAudience::Subcontractor,
        };
    }

    /**
     * The new value of each hidden flag in a diff.
     *
     * @param  array<string, array{from: mixed, to: mixed}>  $diff
     * @return array<string, bool>
     */
    private function hiddenFlags(array $diff): array
    {
        $flags = [];

        foreach (self::HIDDEN_FLAGS as $flag) {
            if (array_key_exists($flag, $diff)) {
                $flags[$flag] = (bool) $diff[$flag]['to'];
            }
        }

        return $flags;
    }

    private function scalar(mixed $value): int|string|null
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        return is_int($value) || is_string($value) ? $value : null;
    }

    private function date(mixed $value): ?string
    {
        return $value instanceof DateTimeInterface ? $value->format('Y-m-d') : null;
    }

    private function minutes(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
