<?php

namespace Tests\Feature\Navigation;

use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

/**
 * The task panel events and the searchable switcher. Sibling scoping on first render is covered by
 * tests/Feature/Pages/Navigation/BreadcrumbsTest.php.
 */
class BreadcrumbsTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    public function test_task_panel_opened_shows_the_task_as_a_task_link_under_its_own_list(): void
    {
        $project = Project::factory()->create();
        $routedList = TaskList::factory()->for($project)->create(['name' => 'Routed list', 'position' => 1]);
        $taskList = TaskList::factory()->for($project)->create(['name' => 'Launch prep', 'position' => 2]);
        $task = Task::factory()->for($taskList)->create(['title' => 'Draft the press release']);

        $breadcrumbs = Livewire::actingAs(User::factory()->admin()->create())
            ->test('navigation.breadcrumbs', ['project' => $project, 'taskList' => $routedList])
            ->dispatch('task-panel-opened', taskId: $task->id);

        $breadcrumbs
            ->assertSeeHtml('href="'.route('projects.task-lists.show', [$project, $taskList]).'"')
            ->assertSeeHtml('data-task-link="'.$task->id.'"')
            ->assertSee('Draft the press release');
    }

    public function test_task_panel_opened_ignores_a_task_the_viewer_cannot_see(): void
    {
        $project = Project::factory()->create();
        $hidden = Task::factory()->for(TaskList::factory()->for($project))->hiddenFromClients()->create(['title' => 'Sub-only task']);

        $breadcrumbs = Livewire::actingAs($this->userOfType(UserType::Client, $project))
            ->test('navigation.breadcrumbs', ['project' => $project])
            ->dispatch('task-panel-opened', taskId: $hidden->id);

        $breadcrumbs->assertSet('task', null)->assertDontSee('Sub-only task');
    }

    public function test_task_panel_opened_ignores_a_task_from_another_project(): void
    {
        $project = Project::factory()->create();
        $otherTask = Task::factory()->create(['title' => 'Other project task']);

        $breadcrumbs = Livewire::actingAs(User::factory()->admin()->create())
            ->test('navigation.breadcrumbs', ['project' => $project])
            ->dispatch('task-panel-opened', taskId: $otherTask->id);

        $breadcrumbs->assertSet('task', null)->assertDontSee('Other project task');
    }

    public function test_task_panel_closed_drops_the_task_and_returns_to_the_routed_list(): void
    {
        $project = Project::factory()->create();
        $routedList = TaskList::factory()->for($project)->create(['name' => 'Routed list']);
        $task = Task::factory()->for(TaskList::factory()->for($project)->create(['name' => 'Launch prep']))->create(['title' => 'Draft the press release']);

        $breadcrumbs = Livewire::actingAs(User::factory()->admin()->create())
            ->test('navigation.breadcrumbs', ['project' => $project, 'taskList' => $routedList, 'task' => $task])
            ->dispatch('task-panel-closed');

        $breadcrumbs
            ->assertSeeHtml('href="'.route('projects.task-lists.show', [$project, $routedList]).'"')
            ->assertDontSeeHtml('data-segment="task"')
            ->assertDontSee('Draft the press release');
    }

    public function test_task_siblings_list_unfinished_tasks_first(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        Task::factory()->for($list)->completed()->create(['title' => 'Finished first', 'position' => 1]);
        $current = Task::factory()->for($list)->create(['title' => 'Open second', 'position' => 2]);
        Task::factory()->for($list)->inProgress()->create(['title' => 'Open third', 'position' => 3]);

        $breadcrumbs = Livewire::actingAs(User::factory()->admin()->create())
            ->test('navigation.breadcrumbs', ['project' => $project, 'task' => $current]);

        $breadcrumbs->assertSeeInOrder(['data-switcher="navmenu"', 'Open second', 'Open third', 'Finished first'], false);
    }

    public function test_long_sibling_lists_become_a_searchable_command_that_stays_scoped(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $tasks = Task::factory()->for($list)->count(13)->sequence(fn ($sequence) => ['title' => 'Visible task '.$sequence->index])->create();
        Task::factory()->for($list)->hiddenFromSubcontractors()->create(['title' => 'Client-only task']);

        $breadcrumbs = Livewire::actingAs($this->userOfType(UserType::Subcontractor, $project))
            ->test('navigation.breadcrumbs', ['project' => $project, 'task' => $tasks->first()]);

        $breadcrumbs
            ->assertSeeHtml('data-switcher="command"')
            ->assertSeeHtml('data-task-link="'.$tasks->last()->id.'"')
            ->assertSee('Visible task 12')
            ->assertDontSee('Client-only task');
    }

    public function test_the_activity_section_links_to_the_project_activity_page(): void
    {
        $project = Project::factory()->create();

        Livewire::actingAs($this->userOfType(UserType::Client, $project))
            ->test('navigation.breadcrumbs', ['project' => $project, 'section' => 'activity'])
            ->assertSeeHtml('data-segment="section"')
            ->assertSeeHtml('href="'.route('projects.activity', $project).'"')
            ->assertSee('Activity');
    }
}
