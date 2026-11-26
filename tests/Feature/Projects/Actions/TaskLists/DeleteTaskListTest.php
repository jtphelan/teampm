<?php

namespace Tests\Feature\Projects\Actions\TaskLists;

use App\Actions\TaskLists\DeleteTaskList;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class DeleteTaskListTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_admin_deletes_an_empty_list(): void
    {
        $list = TaskList::factory()->create();

        app(DeleteTaskList::class)->handle(User::factory()->admin()->create(), $list);

        $this->assertModelMissing($list);
    }

    public function test_a_list_with_tasks_is_not_deleted(): void
    {
        $list = TaskList::factory()->create();
        Task::factory()->for($list)->create();

        $this->assertDeniedAsForbidden(fn () => app(DeleteTaskList::class)->handle(User::factory()->admin()->create(), $list));

        $this->assertModelExists($list);
    }

    public function test_a_list_whose_only_task_is_trashed_is_not_deleted(): void
    {
        $list = TaskList::factory()->create();
        Task::factory()->for($list)->create()->delete();

        $this->assertDeniedAsForbidden(fn () => app(DeleteTaskList::class)->handle(User::factory()->admin()->create(), $list));

        $this->assertModelExists($list);
    }

    public function test_members_are_forbidden_from_deleting_an_empty_list(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();

        $this->assertDeniedAsForbidden(fn () => app(DeleteTaskList::class)->handle($this->userOfType(UserType::Client, $project), $list));
        $this->assertDeniedAsForbidden(fn () => app(DeleteTaskList::class)->handle($this->userOfType(UserType::Subcontractor, $project), $list));

        $this->assertModelExists($list);
    }
}
