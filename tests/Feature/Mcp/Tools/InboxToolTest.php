<?php

namespace Tests\Feature\Mcp\Tools;

use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Mcp\Tools\InboxTool;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class InboxToolTest extends TestCase
{
    use InteractsWithMcp, InteractsWithPolicies, RefreshDatabase;

    public function test_returns_my_notified_comments_new_requests_and_tasks_in_qa(): void
    {
        $this->freezeTime();
        $admin = $this->admin();
        $project = Project::factory()->create(['name' => 'Website']);
        $list = TaskList::factory()->for($project)->create();
        $task = Task::factory()->for($list)->create();
        $read = Comment::factory()->for($task)->create();
        $read->recipients()->attach($admin, ['read_at' => now()]);
        $this->travel(1)->minute();
        $unread = Comment::factory()->for($task)->subcontractorSide()->create(['body_text' => 'Ready for review']);
        $unread->recipients()->attach($admin);
        Comment::factory()->for($task)->create()->recipients()->attach(User::factory()->admin()->create());
        $request = Task::factory()->for($list)->hiddenFromSubcontractors()->create(['creator_id' => $this->userOfType(UserType::Client, $project)->id]);
        Task::factory()->for($list)->hiddenFromSubcontractors()->create();
        $inQa = Task::factory()->for($list)->create(['status' => TaskStatus::QualityAssurance]);

        $response = $this->callTool($admin, InboxTool::class);

        $response->assertOk();
        $response->assertStructuredContentPaths([
            'notified_comments.*.id' => [$unread->id, $read->id],
            'notified_comments.*.read' => [false, true],
            'notified_comments.0.text' => 'Ready for review',
            'notified_comments.0.task.id' => $task->id,
            'notified_comments.0.task.project' => 'Website',
            'needs_triage.*.id' => [$request->id],
            'in_qa.*.id' => [$inQa->id],
        ]);
    }
}
