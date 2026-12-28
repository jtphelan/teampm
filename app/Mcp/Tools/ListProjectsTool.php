<?php

namespace App\Mcp\Tools;

use App\Enums\TaskStatus;
use App\Mcp\Presenters\PersonPresenter;
use App\Models\Project;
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

#[Name('list-projects')]
#[Description('List the TeamPM projects you can see, with their company, owner and number of open tasks. Use a project id with get-project, search-tasks, list-notebooks or project-activity.')]
#[IsReadOnly]
class ListProjectsTool extends TeamPmTool
{
    public function handle(Request $request, PersonPresenter $people): ResponseFactory
    {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'query' => ['nullable', 'string', 'max:100'],
            'include_archived' => ['nullable', 'boolean'],
        ]);

        $search = trim((string) ($validated['query'] ?? ''));

        $projects = Project::query()
            ->visibleTo($actor)
            ->with(['company:id,name', 'owner'])
            ->withCount(['tasks as open_tasks_count' => function (Builder $tasks) use ($actor): void {
                /** @var Builder<Task> $tasks */
                $tasks->visibleTo($actor)->where('tasks.status', '!=', TaskStatus::Completed->value);
            }])
            ->when(! ($validated['include_archived'] ?? false), fn (Builder $query) => $query->whereNull('projects.archived_at'))
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                $query->whereContains('projects.name', $search);
                $query->orWhereHas('company', fn (Builder $company) => $company->whereContains('name', $search));
            }))
            ->orderBy('projects.name')
            ->orderBy('projects.id')
            ->get();

        return Response::structured([
            'projects' => $projects->map(fn (Project $project): array => [
                'id' => $project->id,
                'name' => $project->name,
                'company' => $project->company->name,
                'owner' => $people->name($project->owner, $actor),
                'archived' => $project->archived_at !== null,
                'open_tasks' => (int) $project->getAttribute('open_tasks_count'),
                'url' => route('projects.show', $project),
            ])->values()->all(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('Only projects whose name or company name contains this text.'),
            'include_archived' => $schema->boolean()->description('Include archived projects. Defaults to false.'),
        ];
    }
}
