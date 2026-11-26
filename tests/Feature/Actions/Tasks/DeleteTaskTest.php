<?php

namespace Tests\Feature\Actions\Tasks;

use App\Actions\Tasks\DeleteTask;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class DeleteTaskTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_admin_moves_the_task_to_the_trash(): void
    {
        $task = Task::factory()->create();

        app(DeleteTask::class)->handle(User::factory()->admin()->create(), $task);

        $this->assertSoftDeleted($task);
    }

    /**
     * @return array<string, array{UserType}>
     */
    public static function nonAdminTypes(): array
    {
        return [
            'client' => [UserType::Client],
            'subcontractor' => [UserType::Subcontractor],
        ];
    }

    #[DataProvider('nonAdminTypes')]
    public function test_forbids_members_who_are_not_admins(UserType $type): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);

        $this->assertDeniedAsForbidden(fn () => app(DeleteTask::class)->handle($this->userOfType($type, $project), $task));
        $this->assertNotSoftDeleted($task);
    }
}
