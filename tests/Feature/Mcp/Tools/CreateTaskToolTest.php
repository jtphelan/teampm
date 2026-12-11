<?php

namespace Tests\Feature\Mcp\Tools;

use App\Enums\ActivityType;
use App\Enums\TaskPriority;
use App\Enums\UserType;
use App\Mcp\Tools\CreateTaskTool;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskList;
use App\Notifications\TaskAssignedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class CreateTaskToolTest extends TestCase
{
    use InteractsWithMcp, InteractsWithPolicies, RefreshDatabase;

    public function test_creates_a_task_from_markdown_with_assignees_and_tags(): void
    {
        $admin = $this->admin();
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $tag = Tag::factory()->create(['name' => 'Launch']);
        Notification::fake();

        $response = $this->callTool($admin, CreateTaskTool::class, [
            'task_list_id' => $list->id,
            'title' => 'Point the DNS',
            'subcontractor_description' => 'Check **DNS** first',
            'priority' => 'high',
            'due_on' => '2026-12-20',
            'hidden_from_clients' => true,
            'assignee_ids' => [$subcontractor->id],
            'tag_ids' => [$tag->id],
        ]);

        $task = Task::query()->sole();
        $response->assertOk();
        $response->assertStructuredContentPaths([
            'task.id' => $task->id,
            'task.list.id' => $list->id,
            'task.assignees' => [$subcontractor->name],
            'task.tags' => ['Launch'],
            'task.url' => route('projects.tasks.show', [$project, $task]),
        ]);
        $this->assertSame('Point the DNS', $task->title);
        $this->assertSame('<p>Check <strong>DNS</strong> first</p>', $task->subcontractor_description);
        $this->assertSame(TaskPriority::High, $task->priority);
        $this->assertSame('2026-12-20', $task->due_on?->toDateString());
        $this->assertTrue($task->hidden_from_clients);
        $this->assertSame($admin->id, $task->creator_id);
        $this->assertDatabaseHas('activities', ['task_id' => $task->id, 'type' => ActivityType::TaskCreated->value, 'actor_id' => $admin->id]);
        Notification::assertSentTo($subcontractor, TaskAssignedNotification::class);
    }

    public function test_rejects_a_list_that_does_not_exist(): void
    {
        $response = $this->callTool($this->admin(), CreateTaskTool::class, ['task_list_id' => 999, 'title' => 'Orphan']);

        $response->assertHasErrors(['There is no task list with id 999 that you can see.']);
        $this->assertDatabaseCount('tasks', 0);
    }
}
