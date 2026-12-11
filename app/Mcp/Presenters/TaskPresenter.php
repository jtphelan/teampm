<?php

namespace App\Mcp\Presenters;

use App\Actions\Dashboard\DueDateWindow;
use App\Actions\SanitizeHtml;
use App\Enums\TaskPriority;
use App\Models\Comment;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Tasks for MCP tool output. Only the sides the viewer may see are included (User::visibleSides), comments come through
 * Comment::visibleTo, assignees the viewer may not see are left out, and logged time only appears when the viewer may
 * view it, so the output stays within the visibility matrix whoever the viewer is.
 */
class TaskPresenter
{
    public function __construct(
        private PersonPresenter $people,
        private CommentPresenter $comments,
        private SanitizeHtml $sanitizeHtml,
    ) {}

    /**
     * The relations summary() reads; eager-load them for lists.
     *
     * @return list<string>
     */
    public static function relations(): array
    {
        return ['project:id,name', 'taskList:id,name', 'assignees', 'tags'];
    }

    /**
     * The priority's name as tools take and return it: low, medium or high.
     */
    public static function priorityName(TaskPriority $priority): string
    {
        return strtolower($priority->name);
    }

    /**
     * The priority for a tool's low, medium or high.
     */
    public static function priorityFromName(string $name): ?TaskPriority
    {
        foreach (TaskPriority::cases() as $priority) {
            if (self::priorityName($priority) === strtolower($name)) {
                return $priority;
            }
        }

        return null;
    }

    /**
     * The names priorityFromName() accepts.
     *
     * @return list<string>
     */
    public static function priorityNames(): array
    {
        return array_map(self::priorityName(...), TaskPriority::cases());
    }

    /**
     * The task's URL in the app.
     */
    public static function url(Task $task): string
    {
        return route('projects.tasks.show', ['project' => $task->project_id, 'task' => $task->id]);
    }

    /**
     * One line of a task list: what it is, where it lives, its state and who is on it.
     *
     * @return array<string, mixed>
     */
    public function summary(Task $task, User $viewer, ?DueDateWindow $window = null): array
    {
        $task->loadMissing(self::relations());
        $window ??= DueDateWindow::for($viewer);

        return [
            'id' => $task->id,
            'title' => $task->title,
            'project' => ['id' => $task->project_id, 'name' => $task->project->name],
            'list' => ['id' => $task->task_list_id, 'name' => $task->taskList->name],
            'status' => $task->status->value,
            'priority' => self::priorityName($task->priority),
            'due_on' => $task->due_on?->toDateString(),
            'overdue' => $window->isOverdue($task),
            'assignees' => $task->assignees
                ->filter(fn (User $assignee): bool => $viewer->canSee($assignee))
                ->map(fn (User $assignee): string => $assignee->name)
                ->values()
                ->all(),
            'tags' => $task->tags->map(fn (Tag $tag): string => $tag->name)->values()->all(),
            'url' => self::url($task),
        ];
    }

    /**
     * Everything on a task the viewer may see, with the latest comments on each of their sides.
     *
     * @return array<string, mixed>
     */
    public function detail(Task $task, User $viewer, int $commentsPerSide = 10): array
    {
        $task->loadMissing([...self::relations(), 'creator']);

        $descriptions = [];
        $comments = [];

        foreach ($viewer->visibleSides() as $side) {
            $html = $task->descriptionFor($side);
            $descriptions[$side->value] = $html === null ? null : $this->sanitizeHtml->toPlainText($html);

            $sideComments = Comment::query()
                ->visibleTo($viewer)
                ->whereBelongsTo($task)
                ->where('side', $side->value);

            $latest = (clone $sideComments)
                ->with(CommentPresenter::relations())
                ->latest()
                ->orderByDesc('id')
                ->limit($commentsPerSide)
                ->get()
                ->reverse();

            $comments[$side->value] = [
                'total' => $sideComments->count(),
                'latest' => $latest->map(fn (Comment $comment): array => $this->comments->present($comment, $viewer))->values()->all(),
            ];
        }

        return [
            ...$this->summary($task, $viewer),
            'assignees' => $task->assignees
                ->filter(fn (User $assignee): bool => $viewer->canSee($assignee))
                ->map(fn (User $assignee): array => $this->people->present($assignee, $viewer))
                ->values()
                ->all(),
            'tags' => $task->tags
                ->map(fn (Tag $tag): array => ['id' => $tag->id, 'name' => $tag->name])
                ->values()
                ->all(),
            'estimated_minutes' => $task->estimated_minutes,
            'hidden_from_clients' => $task->hidden_from_clients,
            'hidden_from_subcontractors' => $task->hidden_from_subcontractors,
            'created_by' => $this->people->present($task->creator, $viewer),
            'created_at' => $this->people->moment($task->created_at, $viewer),
            'updated_at' => $this->people->moment($task->updated_at, $viewer),
            'completed_at' => $this->people->moment($task->completed_at, $viewer),
            'logged_minutes' => Gate::forUser($viewer)->allows('viewTime', $task)
                ? (int) TimeEntry::query()->visibleTo($viewer)->whereBelongsTo($task)->sum('minutes')
                : null,
            'descriptions' => $descriptions,
            'comments' => $comments,
        ];
    }
}
