<?php

namespace App\Actions\Tasks;

use App\Enums\Side;
use App\Enums\TaskStatus;
use App\Models\Comment;
use App\Models\Task;
use App\Models\User;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Support\Facades\Gate;

/**
 * What a viewer may do to a task straight from its row in the project's task list: the fields the inline editor may
 * change, and the shortcuts into the task flyout. Everything is decided by TaskPolicy (and CommentPolicy for the
 * comment shortcut); this class only names the outcomes, so the row, the quick-actions toolbar and the inline editor
 * agree on them.
 */
class TaskRowActions
{
    /**
     * The fields the inline editor may change, in toolbar order. `estimated_minutes` is the estimate, `assignees` and
     * `tags` the task's people and tags.
     *
     * @var list<string>
     */
    public const array FIELDS = ['due_on', 'estimated_minutes', 'assignees', 'priority', 'status', 'tags'];

    /**
     * The shortcuts that open the task flyout at one of its sections, in toolbar order.
     *
     * @var list<string>
     */
    public const array SHORTCUTS = ['comment', 'files', 'time'];

    /**
     * The name of a field or shortcut, as the toolbar and the inline editor show it.
     */
    public static function label(string $action): string
    {
        return match ($action) {
            'due_on' => __('Due date'),
            'estimated_minutes' => __('Estimate'),
            'assignees' => __('Assignees'),
            'priority' => __('Priority'),
            'status' => __('Status'),
            'tags' => __('Tags'),
            'comment' => __('Comment'),
            'files' => __('Files'),
            'time' => __('Log time'),
            default => $action,
        };
    }

    /**
     * Every field and shortcut the viewer may use on the task, in toolbar order.
     *
     * @return list<string>
     */
    public function for(User $viewer, Task $task): array
    {
        $gate = Gate::forUser($viewer);

        $fields = array_filter(self::FIELDS, fn (string $field): bool => $this->allows($gate, $task, $field));
        $shortcuts = array_filter(self::SHORTCUTS, fn (string $shortcut): bool => match ($shortcut) {
            'comment' => collect($viewer->visibleSides())->contains(fn (Side $side): bool => $gate->allows('create', [Comment::class, $task, $side])),
            'files' => $gate->allows('view', $task),
            'time' => $gate->allows('trackTime', $task),
        });

        return [...array_values($fields), ...array_values($shortcuts)];
    }

    /**
     * Whether the viewer may change one of the inline editor's fields on the task. Status counts as changeable when
     * the viewer may move the task to at least one status, as in the task flyout.
     */
    public function canEdit(User $viewer, Task $task, string $field): bool
    {
        return $this->allows(Gate::forUser($viewer), $task, $field);
    }

    /**
     * The statuses the viewer may move the task to, or none when they can't change its status.
     *
     * @return list<TaskStatus>
     */
    public function statusOptions(User $viewer, Task $task): array
    {
        return $this->statusesAllowed(Gate::forUser($viewer), $task);
    }

    private function allows(GateContract $gate, Task $task, string $field): bool
    {
        return match ($field) {
            'due_on', 'estimated_minutes', 'priority' => $gate->allows('updateField', [$task, $field]),
            'status' => $this->statusesAllowed($gate, $task) !== [],
            'assignees' => $gate->allows('assign', $task),
            'tags' => $gate->allows('manageTags', $task),
            default => false,
        };
    }

    /**
     * @return list<TaskStatus>
     */
    private function statusesAllowed(GateContract $gate, Task $task): array
    {
        if ($gate->denies('updateField', [$task, 'status'])) {
            return [];
        }

        return array_values(array_filter(
            TaskStatus::cases(),
            fn (TaskStatus $status): bool => $gate->allows('updateStatus', [$task, $status]),
        ));
    }
}
