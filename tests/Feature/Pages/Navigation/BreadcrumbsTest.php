<?php

namespace Tests\Feature\Pages\Navigation;

use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class BreadcrumbsTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    /**
     * A project with a visible list and task, siblings hidden from each side, and a project nobody here belongs to.
     *
     * @return array{project: Project, list: TaskList, task: Task}
     */
    private function workspace(): array
    {
        $project = Project::factory()->create(['name' => 'Harbour Rebuild']);
        Project::factory()->create(['name' => 'Secret Orchard Project']);

        $list = TaskList::factory()->for($project)->create(['name' => 'Launch prep', 'position' => 1]);
        TaskList::factory()->for($project)->hiddenFromClients()->create(['name' => 'Sub-only list', 'position' => 2]);
        TaskList::factory()->for($project)->hiddenFromSubcontractors()->create(['name' => 'Client-only list', 'position' => 3]);

        $task = Task::factory()->for($list)->create(['title' => 'Draft the press release', 'position' => 1]);
        Task::factory()->for($list)->hiddenFromClients()->create(['title' => 'Sub-only task', 'position' => 2]);
        Task::factory()->for($list)->hiddenFromSubcontractors()->create(['title' => 'Client-only task', 'position' => 3]);

        return ['project' => $project, 'list' => $list, 'task' => $task];
    }

    public function test_client_siblings_exclude_hidden_lists_hidden_tasks_and_other_projects(): void
    {
        ['project' => $project, 'task' => $task] = $this->workspace();

        Livewire::actingAs($this->userOfType(UserType::Client, $project))
            ->test('navigation.breadcrumbs', ['project' => $project, 'task' => $task])
            ->assertSee(['Harbour Rebuild', 'Launch prep', 'Draft the press release', 'Client-only list', 'Client-only task'])
            ->assertDontSee('Secret Orchard Project')
            ->assertDontSee('Sub-only list')
            ->assertDontSee('Sub-only task');
    }

    public function test_subcontractor_siblings_exclude_hidden_lists_hidden_tasks_and_other_projects(): void
    {
        ['project' => $project, 'task' => $task] = $this->workspace();

        Livewire::actingAs($this->userOfType(UserType::Subcontractor, $project))
            ->test('navigation.breadcrumbs', ['project' => $project, 'task' => $task])
            ->assertSee(['Harbour Rebuild', 'Launch prep', 'Draft the press release', 'Sub-only list', 'Sub-only task'])
            ->assertDontSee('Secret Orchard Project')
            ->assertDontSee('Client-only list')
            ->assertDontSee('Client-only task');
    }

    public function test_admin_siblings_include_every_project_list_and_task(): void
    {
        ['project' => $project, 'task' => $task] = $this->workspace();

        Livewire::actingAs(User::factory()->admin()->create())
            ->test('navigation.breadcrumbs', ['project' => $project, 'task' => $task])
            ->assertSee([
                'Secret Orchard Project',
                'Sub-only list',
                'Client-only list',
                'Sub-only task',
                'Client-only task',
            ]);
    }

    public function test_hidden_siblings_never_reach_the_task_page_html(): void
    {
        ['project' => $project, 'task' => $task] = $this->workspace();

        $this->actingAs($this->userOfType(UserType::Client, $project))
            ->get(route('projects.tasks.show', [$project, $task]))
            ->assertOk()
            ->assertSee('Draft the press release')
            ->assertDontSee('Secret Orchard Project')
            ->assertDontSee('Sub-only list')
            ->assertDontSee('Sub-only task');
    }

    public function test_the_list_segment_follows_the_routed_list(): void
    {
        ['project' => $project, 'list' => $list] = $this->workspace();

        Livewire::actingAs(User::factory()->admin()->create())
            ->test('navigation.breadcrumbs', ['project' => $project, 'taskList' => $list])
            ->assertSee(route('projects.task-lists.show', [$project, $list]))
            ->assertDontSee('Draft the press release');
    }
}
