<?php

namespace Tests\Feature\Mcp\Tools;

use App\Enums\TaskPriority;
use App\Enums\UserType;
use App\Mcp\Tools\UpdateTaskTool;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskList;
use App\Notifications\TaskAssignedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class UpdateTaskToolTest extends TestCase
{
    use InteractsWithActions, InteractsWithMcp, InteractsWithPolicies, RefreshDatabase;

    public function test_changes_fields_assignees_and_tags_in_one_call(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $kept = $this->userOfType(UserType::Subcontractor, $project);
        $removed = $this->userOfType(UserType::Client, $project);
        $added = $this->userOfType(UserType::Subcontractor, $project);
        $keptTag = Tag::factory()->create();
        $removedTag = Tag::factory()->create();
        $addedTag = Tag::factory()->create();
        $task->assignees()->attach([$kept->id, $removed->id]);
        $task->tags()->attach([$keptTag->id, $removedTag->id]);
        Notification::fake();

        $response = $this->callTool($this->admin(), UpdateTaskTool::class, [
            'task_id' => $task->id,
            'title' => 'Ship the release',
            'subcontractor_description' => 'Do **this**',
            'priority' => 'high',
            'due_on' => '2026-12-24',
            'add_assignee_ids' => [$added->id],
            'remove_assignee_ids' => [$removed->id],
            'add_tag_ids' => [$addedTag->id],
            'remove_tag_ids' => [$removedTag->id],
        ]);

        $response->assertOk();
        $response->assertStructuredContentPaths([
            'changed' => ['title', 'subcontractor_description', 'priority', 'due_on', 'assignees', 'tags'],
            'task.title' => 'Ship the release',
            'task.priority' => 'high',
        ]);
        $task->refresh();
        $this->assertSame('Ship the release', $task->title);
        $this->assertSame('<p>Do <strong>this</strong></p>', $task->subcontractor_description);
        $this->assertSame(TaskPriority::High, $task->priority);
        $this->assertSame('2026-12-24', $task->due_on?->toDateString());
        $this->assertEqualsCanonicalizing([$kept->id, $added->id], $task->assignees()->pluck('users.id')->all());
        $this->assertEqualsCanonicalizing([$keptTag->id, $addedTag->id], $task->tags()->pluck('tags.id')->all());
        Notification::assertSentTo($added, TaskAssignedNotification::class);
        Notification::assertNotSentTo($kept, TaskAssignedNotification::class);
    }

    public function test_changes_nothing_when_one_assignee_cannot_see_the_task(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->hiddenFromClients()->create(['title' => 'Original']);
        $client = $this->userOfType(UserType::Client, $project);

        $response = $this->callTool($this->admin(), UpdateTaskTool::class, [
            'task_id' => $task->id,
            'title' => 'Renamed',
            'add_assignee_ids' => [$client->id],
        ]);

        $response->assertHasErrors([$client->name.' can’t be assigned, because they can’t see this task.']);
        $this->assertSame('Original', $task->refresh()->title);
        $this->assertSame([], $task->assignees()->pluck('users.id')->all());
        $this->assertDatabaseCount('activities', 0);
    }

    public function test_rejects_a_call_with_nothing_to_change(): void
    {
        $task = Task::factory()->create();

        $response = $this->callTool($this->admin(), UpdateTaskTool::class, ['task_id' => $task->id]);

        $response->assertHasErrors(['Pass at least one field to change.']);
    }
}
