<?php

namespace Tests\Feature\Mcp\Tools;

use App\Actions\Tasks\UpdateTask;
use App\Enums\TaskPriority;
use App\Mcp\Tools\ProjectActivityTool;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\TestCase;

class ProjectActivityToolTest extends TestCase
{
    use InteractsWithActions, InteractsWithMcp, RefreshDatabase;

    public function test_describes_what_happened_on_one_task_as_sentences(): void
    {
        $admin = $this->admin();
        $admin->forceFill(['name' => 'Ada Admin'])->save();
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $otherTask = $this->taskIn($project);
        app(UpdateTask::class)->handle($admin, $task, ['priority' => TaskPriority::High->value]);
        app(UpdateTask::class)->handle($admin, $otherTask, ['title' => 'Elsewhere']);

        $taskResponse = $this->callTool($admin, ProjectActivityTool::class, ['task_id' => $task->id]);
        $projectResponse = $this->callTool($admin, ProjectActivityTool::class, ['project_id' => $project->id]);

        $taskResponse->assertOk();
        $taskResponse->assertStructuredContentPaths([
            'has_more' => false,
            'activities.*.type' => ['task_priority_changed'],
            'activities.0.summary' => 'Ada Admin changed the priority from Medium to High',
            'activities.0.task.id' => $task->id,
        ]);
        $projectResponse->assertStructuredContentPath('activities.*.task.id', [$otherTask->id, $task->id]);
    }

    public function test_rejects_a_project_that_does_not_exist(): void
    {
        $response = $this->callTool($this->admin(), ProjectActivityTool::class, ['project_id' => 999]);

        $response->assertHasErrors(['There is no project with id 999 that you can see.']);
    }
}
