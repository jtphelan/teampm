<?php

namespace Tests\Feature\Projects\Actions\TaskLists;

use App\Actions\TaskLists\ReorderTaskLists;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class ReorderTaskListsTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    /**
     * @return list<string>
     */
    private function listNamesInOrder(Project $project): array
    {
        return $project->taskLists()->orderBy('id')->pluck('name')->all();
    }

    public function test_admin_moves_a_list_and_the_project_lists_are_renumbered(): void
    {
        $project = Project::factory()->create();
        TaskList::factory()->for($project)->create(['name' => 'Design', 'position' => 0]);
        TaskList::factory()->for($project)->create(['name' => 'Build', 'position' => 5]);
        $launch = TaskList::factory()->for($project)->create(['name' => 'Launch', 'position' => 9]);
        TaskList::factory()->create(['name' => 'Elsewhere', 'position' => 0]);

        app(ReorderTaskLists::class)->handle(User::factory()->admin()->create(), $launch, 0);

        $this->assertSame(['Launch', 'Design', 'Build'], $this->listNamesInOrder($project));
        $this->assertSame([0, 1, 2], $project->taskLists()->pluck('position')->all());
    }

    public function test_a_position_past_the_end_puts_the_list_last(): void
    {
        $project = Project::factory()->create();
        $design = TaskList::factory()->for($project)->create(['name' => 'Design', 'position' => 0]);
        TaskList::factory()->for($project)->create(['name' => 'Build', 'position' => 1]);

        app(ReorderTaskLists::class)->handle(User::factory()->admin()->create(), $design, 40);

        $this->assertSame(['Build', 'Design'], $this->listNamesInOrder($project));
    }

    public function test_members_are_forbidden_from_reordering_lists(): void
    {
        $project = Project::factory()->create();
        TaskList::factory()->for($project)->create(['name' => 'Design', 'position' => 0]);
        $build = TaskList::factory()->for($project)->create(['name' => 'Build', 'position' => 1]);

        $this->assertDeniedAsForbidden(fn () => app(ReorderTaskLists::class)->handle($this->userOfType(UserType::Client, $project), $build, 0));
        $this->assertDeniedAsForbidden(fn () => app(ReorderTaskLists::class)->handle($this->userOfType(UserType::Subcontractor, $project), $build, 0));

        $this->assertSame(['Design', 'Build'], $this->listNamesInOrder($project));
    }
}
