<?php

namespace Tests\Feature\Mcp\Tools;

use App\Enums\ActivityType;
use App\Enums\TaskStatus;
use App\Mcp\Tools\BeginTaskTool;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\TestCase;

class BeginTaskToolTest extends TestCase
{
    use InteractsWithActions, InteractsWithMcp, RefreshDatabase;

    public function test_sets_the_status_to_in_progress_once(): void
    {
        $admin = $this->admin();
        $task = $this->taskIn(Project::factory()->create());

        $first = $this->callTool($admin, BeginTaskTool::class, ['task_id' => $task->id]);
        $second = $this->callTool($admin, BeginTaskTool::class, ['task_id' => $task->id]);

        $first->assertOk();
        $first->assertStructuredContentPaths(['changed' => true, 'task.status' => 'in_progress']);
        $second->assertStructuredContentPath('changed', false);
        $this->assertSame(TaskStatus::InProgress, $task->refresh()->status);
        $this->assertDatabaseCount('activities', 1);
        $this->assertDatabaseHas('activities', ['task_id' => $task->id, 'type' => ActivityType::TaskStatusChanged->value, 'actor_id' => $admin->id]);
    }
}
