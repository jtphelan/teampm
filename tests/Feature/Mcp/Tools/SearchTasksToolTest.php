<?php

namespace Tests\Feature\Mcp\Tools;

use App\Mcp\Tools\SearchTasksTool;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\TestCase;

class SearchTasksToolTest extends TestCase
{
    use InteractsWithMcp, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-10 18:00:00');
    }

    public function test_returns_my_open_assigned_tasks_soonest_due_first_with_no_arguments(): void
    {
        $admin = $this->admin();
        $list = TaskList::factory()->create();
        $undated = $this->assignedTask($admin, $list, ['title' => 'Undated']);
        $dueSoon = $this->assignedTask($admin, $list, ['title' => 'Due soon', 'due_on' => '2026-12-12']);
        $this->assignedTask($admin, $list, ['title' => 'Done', 'status' => 'completed']);
        $this->assignedTask(User::factory()->admin()->create(), $list, ['title' => 'Someone else’s']);
        $this->assignedTask($admin, TaskList::factory()->for(Project::factory()->archived())->create(), ['title' => 'Archived']);

        $response = $this->callTool($admin, SearchTasksTool::class);

        $response->assertOk();
        $response->assertStructuredContentPaths([
            'filters.assigned_to' => 'me',
            'filters.status' => 'open',
            'tasks.*.id' => [$dueSoon->id, $undated->id],
            'tasks.0.due_on' => '2026-12-12',
            'has_more' => false,
        ]);
    }

    public function test_returns_every_task_with_a_tag_in_a_project_whoever_is_assigned(): void
    {
        $admin = $this->admin();
        $list = TaskList::factory()->create();
        $tag = Tag::factory()->create(['name' => 'Urgent']);
        $open = $this->assignedTask(User::factory()->admin()->create(), $list, ['title' => 'A open']);
        $completed = Task::factory()->for($list)->completed()->create(['title' => 'B completed']);
        Task::factory()->for($list)->create(['title' => 'C untagged']);
        $elsewhere = Task::factory()->create(['title' => 'D in another project']);
        $open->tags()->attach($tag);
        $completed->tags()->attach($tag);
        $elsewhere->tags()->attach($tag);

        $response = $this->callTool($admin, SearchTasksTool::class, [
            'project_id' => $list->project_id,
            'tags' => ['URGENT'],
            'status' => 'all',
        ]);

        $response->assertOk();
        $response->assertStructuredContentPaths([
            'filters.assigned_to' => 'anyone',
            'tasks.*.id' => [$open->id, $completed->id],
            'tasks.0.tags' => ['Urgent'],
        ]);
    }

    public function test_rejects_a_tag_name_that_does_not_exist(): void
    {
        $response = $this->callTool($this->admin(), SearchTasksTool::class, ['tags' => ['nope']]);

        $response->assertHasErrors(['No tag matches nope. Use list-tags to see the tags.']);
    }

    public function test_matches_a_task_id_or_description_text(): void
    {
        $admin = $this->admin();
        $byDescription = Task::factory()->create(['title' => 'Checkout', 'subcontractor_description' => '<p>Fix the <strong>payment timeout</strong> on Safari</p>']);
        $byId = Task::factory()->create(['title' => 'Unrelated']);

        $descriptionMatch = $this->callTool($admin, SearchTasksTool::class, ['query' => 'payment timeout']);
        $idMatch = $this->callTool($admin, SearchTasksTool::class, ['query' => '#'.$byId->id]);

        $descriptionMatch->assertStructuredContentPath('tasks.*.id', [$byDescription->id]);
        $idMatch->assertStructuredContentPath('tasks.*.id', [$byId->id]);
    }

    public function test_returns_only_open_tasks_due_before_today_for_overdue(): void
    {
        $admin = $this->admin();
        $list = TaskList::factory()->create();
        $overdue = $this->assignedTask($admin, $list, ['due_on' => '2026-12-09']);
        $this->assignedTask($admin, $list, ['due_on' => '2026-12-09', 'status' => 'completed']);
        $this->assignedTask($admin, $list, ['due_on' => '2026-12-10']);

        $response = $this->callTool($admin, SearchTasksTool::class, ['due' => 'overdue']);

        $response->assertStructuredContentPaths([
            'tasks.*.id' => [$overdue->id],
            'tasks.0.overdue' => true,
        ]);
    }

    public function test_returns_tasks_assigned_to_another_user(): void
    {
        $colleague = User::factory()->admin()->create();
        $theirs = $this->assignedTask($colleague, TaskList::factory()->create());

        $response = $this->callTool($this->admin(), SearchTasksTool::class, ['assigned_to' => (string) $colleague->id]);

        $response->assertStructuredContentPath('tasks.*.id', [$theirs->id]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function assignedTask(User $assignee, TaskList $list, array $attributes = []): Task
    {
        $task = Task::factory()->for($list)->create($attributes);
        $task->assignees()->attach($assignee);

        return $task;
    }
}
