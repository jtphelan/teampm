<?php

namespace Tests\Feature\Actions\Tasks;

use App\Actions\Tasks\RestoreTask;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class RestoreTaskTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_admin_restores_a_trashed_task(): void
    {
        $task = Task::factory()->create();
        $task->delete();

        app(RestoreTask::class)->handle(User::factory()->admin()->create(), $task);

        $this->assertNotSoftDeleted($task);
    }

    public function test_hides_a_trashed_task_from_members(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $task->delete();

        $this->assertDeniedAsNotFound(fn () => app(RestoreTask::class)->handle($this->userOfType(UserType::Subcontractor, $project), $task));
        $this->assertSoftDeleted($task);
    }
}
