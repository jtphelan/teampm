<?php

namespace App\Mcp\Tools;

use App\Actions\Activity\ActivityFeed;
use App\Enums\ActivityCategory;
use App\Mcp\Presenters\ActivityPresenter;
use App\Models\Activity;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('project-activity')]
#[Description('What happened recently on a project, or on one task: tasks created and changed, comments, files, logged time, notebooks and lists, newest first, as short sentences. Each page holds 30 activities.')]
#[IsReadOnly]
class ProjectActivityTool extends TeamPmTool
{
    public function handle(Request $request, ActivityFeed $feed, ActivityPresenter $activities): ResponseFactory
    {
        $actor = $this->actor($request);
        $categories = array_map(fn (ActivityCategory $category): string => $category->value, $feed->categories($actor));

        $validated = $request->validate([
            'project_id' => ['required_without:task_id', 'nullable', 'integer'],
            'task_id' => ['nullable', 'integer'],
            'category' => ['nullable', Rule::in($categories)],
            'pages' => ['nullable', 'integer', 'min:1', 'max:'.ActivityFeed::MAX_PAGES],
        ]);

        $category = isset($validated['category']) ? ActivityCategory::from($validated['category']) : null;
        $pages = (int) ($validated['pages'] ?? 1);

        $page = isset($validated['task_id'])
            ? $feed->forTask($actor, $this->findTask($actor, $validated['task_id']), $category, $pages)
            : $feed->forProject($actor, $this->findProject($actor, $validated['project_id']), $category, $pages);

        return Response::structured([
            'has_more' => $page->hasMore,
            'activities' => $page->activities
                ->map(fn (Activity $activity): array => $activities->present($activity, $actor, $page->tags))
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
            'project_id' => $schema->integer()->description('The project. Required unless task_id is given.'),
            'task_id' => $schema->integer()->description('Only this task\'s history.'),
            'category' => $schema->string()->enum(array_map(fn (ActivityCategory $category): string => $category->value, ActivityCategory::cases()))->description('Only one kind of activity.'),
            'pages' => $schema->integer()->min(1)->max(ActivityFeed::MAX_PAGES)->description('How many pages of 30 to return. Defaults to 1.'),
        ];
    }
}
