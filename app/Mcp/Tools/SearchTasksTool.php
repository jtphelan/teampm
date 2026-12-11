<?php

namespace App\Mcp\Tools;

use App\Actions\Dashboard\DueDateWindow;
use App\Actions\Dashboard\MyTasks;
use App\Enums\TaskStatus;
use App\Mcp\Presenters\TaskPresenter;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('search-tasks')]
#[Description('Find tasks. With no arguments it returns your open tasks assigned to you, soonest due first ("my active tasks"). Filter by project, list, tags, text (title, #id or description), status, assignee and due date. Once you filter by project, list, tag or text, tasks assigned to anyone are included unless you set assigned_to. For every task with a tag in a project, pass project_id, tags and status "all".')]
#[IsReadOnly]
class SearchTasksTool extends TeamPmTool
{
    public const int DEFAULT_LIMIT = 25;

    public const int MAX_LIMIT = 100;

    public function handle(Request $request, MyTasks $myTasks, TaskPresenter $tasks): ResponseFactory
    {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'project_id' => ['nullable', 'integer'],
            'task_list_id' => ['nullable', 'integer'],
            'tag_ids' => ['nullable', 'array', 'max:20'],
            'tag_ids.*' => ['integer'],
            'tags' => ['nullable', 'array', 'max:20'],
            'tags.*' => ['string', 'max:50'],
            'query' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(self::statusFilters())],
            'assigned_to' => ['nullable', 'regex:/^(me|anyone|\d+)$/'],
            'due' => ['nullable', Rule::in(['overdue', 'today', 'this_week'])],
            'include_archived' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ], [
            'assigned_to.regex' => __('assigned_to must be "me", "anyone" or a user id.'),
        ]);

        $search = trim((string) ($validated['query'] ?? ''));
        $tagIds = $this->tagIds($actor, $validated['tag_ids'] ?? [], $validated['tags'] ?? []);
        $isScoped = isset($validated['project_id']) || isset($validated['task_list_id']) || $tagIds !== null || $search !== '';
        $assignedTo = (string) ($validated['assigned_to'] ?? ($isScoped ? 'anyone' : 'me'));
        $status = (string) ($validated['status'] ?? 'open');
        $limit = (int) ($validated['limit'] ?? self::DEFAULT_LIMIT);
        $window = DueDateWindow::for($actor);

        $query = Task::query()
            ->visibleTo($actor)
            ->with(TaskPresenter::relations());

        if (! ($validated['include_archived'] ?? false)) {
            $query->whereIn('tasks.project_id', Project::query()->whereNull('archived_at')->select('projects.id'));
        }

        if (isset($validated['project_id'])) {
            $query->where('tasks.project_id', $this->findProject($actor, $validated['project_id'])->getKey());
        }

        if (isset($validated['task_list_id'])) {
            $query->where('tasks.task_list_id', $this->findList($actor, $validated['task_list_id'])->getKey());
        }

        if ($tagIds !== null) {
            $query->whereHas('tags', fn (Builder $tags) => $tags->whereKey($tagIds));
        }

        if ($search !== '') {
            $this->matchText($query, $actor, $search);
        }

        match ($status) {
            'all' => null,
            'open' => $query->where('tasks.status', '!=', TaskStatus::Completed->value),
            default => $query->where('tasks.status', $status),
        };

        if ($assignedTo !== 'anyone') {
            $assignee = $assignedTo === 'me' ? $actor : $this->visibleUser($actor, (int) $assignedTo);
            $query->whereHas('assignees', fn (Builder $assignees) => $assignees->whereKey($assignee->getKey()));
        }

        match ($validated['due'] ?? null) {
            'overdue' => $query
                ->where('tasks.due_on', '<', $window->todayDate())
                ->where('tasks.status', '!=', TaskStatus::Completed->value),
            'today' => $query
                ->where('tasks.due_on', '>=', $window->todayDate())
                ->where('tasks.due_on', '<', $window->tomorrowDate()),
            'this_week' => $query
                ->where('tasks.due_on', '>=', $window->todayDate())
                ->where('tasks.due_on', '<', $window->nextWeekDate()),
            default => null,
        };

        $results = $myTasks->orderByDueDate($query)->limit($limit + 1)->get();

        return Response::structured([
            'filters' => ['assigned_to' => $assignedTo, 'status' => $status],
            'count' => min($results->count(), $limit),
            'has_more' => $results->count() > $limit,
            'tasks' => $results
                ->take($limit)
                ->map(fn (Task $task): array => $tasks->summary($task, $actor, $window))
                ->values()
                ->all(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'project_id' => $schema->integer()->description('Only tasks in this project.'),
            'task_list_id' => $schema->integer()->description('Only tasks in this task list.'),
            'tags' => $schema->array()->items($schema->string())->description('Only tasks with any of these tag names (case-insensitive).'),
            'tag_ids' => $schema->array()->items($schema->integer())->description('Only tasks with any of these tag ids.'),
            'query' => $schema->string()->description('Text to find in the title or either description, or #123 for task 123.'),
            'status' => $schema->string()->enum(self::statusFilters())->description('"open" (the default) is every status but completed; "all" includes completed tasks.'),
            'assigned_to' => $schema->string()->description('"me", "anyone" or a user id. Defaults to "me" with no project, list, tag or text filter, otherwise "anyone".'),
            'due' => $schema->string()->enum(['overdue', 'today', 'this_week'])->description('Only tasks overdue, due today, or due from today to Sunday.'),
            'include_archived' => $schema->boolean()->description('Include tasks in archived projects. Defaults to false.'),
            'limit' => $schema->integer()->min(1)->max(self::MAX_LIMIT)->description('The most tasks to return. Defaults to '.self::DEFAULT_LIMIT.'.'),
        ];
    }

    /**
     * The status filter's values: open, all, or one status.
     *
     * @return list<string>
     */
    private static function statusFilters(): array
    {
        return ['open', 'all', ...array_map(fn (TaskStatus $status): string => $status->value, TaskStatus::cases())];
    }

    /**
     * Match the title, a "#123" task id, or the description of a side the viewer can see, like the search palette.
     *
     * @param  Builder<Task>  $query
     */
    private function matchText(Builder $query, User $actor, string $search): void
    {
        $taskId = preg_match('/^#?(\d{1,9})$/', $search, $matches) === 1 ? (int) $matches[1] : null;
        $descriptionTerms = array_unique([$search, htmlspecialchars($search, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')]);

        $query->where(function (Builder $query) use ($actor, $search, $taskId, $descriptionTerms): void {
            $query->whereContains('tasks.title', $search);

            if ($taskId !== null) {
                $query->orWhere('tasks.id', $taskId);
            }

            foreach ($actor->visibleSides() as $side) {
                foreach ($descriptionTerms as $term) {
                    $query->orWhereContains('tasks.'.$side->descriptionColumn(), $term);
                }
            }
        });
    }

    /**
     * The ids of the tags named or given, or null when the filter is unused.
     *
     * @param  array<int, mixed>  $ids
     * @param  array<int, mixed>  $names
     * @return list<int>|null
     *
     * @throws ValidationException when a tag doesn't exist or the actor can't use it
     */
    private function tagIds(User $actor, array $ids, array $names): ?array
    {
        $ids = array_values(array_unique(array_map(intval(...), $ids)));
        $names = array_values(array_unique(array_filter(array_map(fn (mixed $name): string => mb_strtolower(trim((string) $name)), $names))));

        if ($ids === [] && $names === []) {
            return null;
        }

        $found = Tag::query()
            ->usableBy($actor)
            ->where(function (Builder $tags) use ($ids, $names): void {
                $tags->whereKey($ids);

                foreach ($names as $name) {
                    $tags->orWhereRaw('lower(name) = ?', [$name]);
                }
            })
            ->get();

        $foundIds = array_map(intval(...), $found->modelKeys());
        $missingIds = array_diff($ids, $foundIds);
        $missingNames = array_diff($names, $found->map(fn (Tag $tag): string => mb_strtolower($tag->name))->all());

        if ($missingIds !== [] || $missingNames !== []) {
            throw ValidationException::withMessages([
                'tags' => __('No tag matches :tags. Use list-tags to see the tags.', [
                    'tags' => implode(', ', [...array_map(fn (int $id): string => '#'.$id, $missingIds), ...$missingNames]),
                ]),
            ]);
        }

        return array_values($foundIds);
    }

    /**
     * @throws ValidationException when there is no such user the actor may see
     */
    private function visibleUser(User $actor, int $id): User
    {
        $user = User::query()->find($id);

        if (! $user instanceof User || ! $actor->canSee($user)) {
            throw ValidationException::withMessages(['assigned_to' => __('There is no user with id :id that you can see.', ['id' => $id])]);
        }

        return $user;
    }
}
