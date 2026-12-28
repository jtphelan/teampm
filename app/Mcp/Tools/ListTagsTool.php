<?php

namespace App\Mcp\Tools;

use App\Enums\TaskStatus;
use App\Models\Tag;
use App\Models\Task;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-tags')]
#[Description('List the tags you can put on tasks. Tags are shared by every project. With project_id, each tag also has its number of open and total tasks in that project; use search-tasks with tags to list those tasks.')]
#[IsReadOnly]
class ListTagsTool extends TeamPmTool
{
    public function handle(Request $request): ResponseFactory
    {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'query' => ['nullable', 'string', 'max:50'],
            'project_id' => ['nullable', 'integer'],
        ]);

        $search = trim((string) ($validated['query'] ?? ''));
        $project = isset($validated['project_id']) ? $this->findProject($actor, $validated['project_id']) : null;

        $projectTasks = function (Builder $tasks, bool $openOnly) use ($actor, $project): void {
            /** @var Builder<Task> $tasks */
            $tasks->visibleTo($actor)->where('tasks.project_id', $project?->getKey());

            if ($openOnly) {
                $tasks->where('tasks.status', '!=', TaskStatus::Completed->value);
            }
        };

        $tags = Tag::query()
            ->usableBy($actor)
            ->when($search !== '', fn (Builder $query) => $query->whereContains('name', $search))
            ->when($project !== null, fn (Builder $query) => $query->withCount([
                'tasks as project_tasks_count' => fn (Builder $tasks) => $projectTasks($tasks, false),
                'tasks as project_open_tasks_count' => fn (Builder $tasks) => $projectTasks($tasks, true),
            ]))
            ->orderBy('name')
            ->get();

        return Response::structured([
            'tags' => $tags->map(fn (Tag $tag): array => array_filter([
                'id' => $tag->id,
                'name' => $tag->name,
                'color' => $tag->color,
                'project_tasks' => $project === null ? null : (int) $tag->getAttribute('project_tasks_count'),
                'project_open_tasks' => $project === null ? null : (int) $tag->getAttribute('project_open_tasks_count'),
            ], fn (mixed $value): bool => $value !== null))->values()->all(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('Only tags whose name contains this text.'),
            'project_id' => $schema->integer()->description('Count each tag\'s tasks in this project.'),
        ];
    }
}
