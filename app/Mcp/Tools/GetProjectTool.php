<?php

namespace App\Mcp\Tools;

use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Mcp\Presenters\PersonPresenter;
use App\Mcp\Presenters\TaskPresenter;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get-project')]
#[Description('Get one project: its task lists (ids for create-task and search-tasks), the people on it (ids for assignees and comment notifications), the tags you can use, and the status and priority values.')]
#[IsReadOnly]
class GetProjectTool extends TeamPmTool
{
    public function handle(Request $request, PersonPresenter $people): ResponseFactory
    {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'project_id' => ['required', 'integer'],
        ]);

        $project = $this->findProject($actor, $validated['project_id']);
        $project->loadMissing(['company:id,name', 'owner']);

        $lists = TaskList::query()
            ->visibleTo($actor)
            ->whereBelongsTo($project)
            ->withCount(['tasks as open_tasks_count' => function (Builder $tasks) use ($actor): void {
                /** @var Builder<Task> $tasks */
                $tasks->visibleTo($actor)->where('tasks.status', '!=', TaskStatus::Completed->value);
            }])
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $members = User::query()
            ->whereNull('deactivated_at')
            ->where(fn (Builder $users) => $users
                ->where('type', UserType::Admin->value)
                ->orWhereHas('projects', fn (Builder $projects) => $projects->whereKey($project->getKey())))
            ->with('company:id,name')
            ->orderBy('name')
            ->get()
            ->filter(fn (User $user): bool => $actor->canSee($user));

        $tags = Tag::query()->usableBy($actor)->orderBy('name')->get();

        return Response::structured([
            'id' => $project->id,
            'name' => $project->name,
            'company' => $project->company->name,
            'owner' => $project->owner === null ? null : $people->present($project->owner, $actor),
            'archived' => $project->archived_at !== null,
            'url' => route('projects.show', $project),
            'lists' => $lists->map(fn (TaskList $list): array => [
                'id' => $list->id,
                'name' => $list->name,
                'hidden_from_clients' => $list->hidden_from_clients,
                'hidden_from_subcontractors' => $list->hidden_from_subcontractors,
                'open_tasks' => (int) $list->getAttribute('open_tasks_count'),
            ])->values()->all(),
            'people' => $members->map(fn (User $user): array => [
                ...$people->present($user, $actor),
                'company' => $actor->isAdmin() ? $user->company?->name : null,
            ])->values()->all(),
            'tags' => $tags->map(fn (Tag $tag): array => ['id' => $tag->id, 'name' => $tag->name])->values()->all(),
            'statuses' => array_map(fn (TaskStatus $status): string => $status->value, TaskStatus::cases()),
            'priorities' => TaskPresenter::priorityNames(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'project_id' => $schema->integer()->description('The project id, from list-projects.')->required(),
        ];
    }
}
