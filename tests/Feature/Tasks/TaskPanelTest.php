<?php

namespace Tests\Feature\Tasks;

use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class TaskPanelTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    /**
     * @return array<string, array{UserType, string}>
     */
    public static function hiddenTaskCases(): array
    {
        return [
            'client, task hidden from clients' => [UserType::Client, 'hiddenFromClients'],
            'subcontractor, task hidden from subcontractors' => [UserType::Subcontractor, 'hiddenFromSubcontractors'],
        ];
    }

    #[DataProvider('hiddenTaskCases')]
    public function test_a_direct_url_to_a_hidden_task_returns_404(UserType $type, string $hiddenState): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->{$hiddenState}()->create();

        $response = $this->actingAs($this->userOfType($type, $project))->get(route('projects.tasks.show', [$project, $task]));

        $response->assertNotFound();
    }

    public function test_open_loads_a_visible_task_and_dispatches_task_panel_opened(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['title' => 'Draft the press release']);

        $component = Livewire::actingAs($this->userOfType(UserType::Client, $project))
            ->test('tasks.panel', ['project' => $project])
            ->call('open', $task->id);

        $component
            ->assertSet('taskId', $task->id)
            ->assertSet('isOpen', true)
            ->assertDispatched('task-panel-opened', taskId: $task->id)
            ->assertSee('Draft the press release');
    }

    #[DataProvider('hiddenTaskCases')]
    public function test_open_refuses_a_hidden_task_with_404_and_keeps_the_open_task(UserType $type, string $hiddenState): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $visible = Task::factory()->for($list)->create();
        $hidden = Task::factory()->for($list)->{$hiddenState}()->create(['title' => 'Hidden plans']);
        $viewer = $this->userOfType($type, $project);

        $this->assertOpenIsRefused($viewer, $project, $visible, $hidden);
    }

    public function test_open_refuses_a_task_from_another_project_with_404_even_for_admins(): void
    {
        $project = Project::factory()->create();
        $visible = Task::factory()->for(TaskList::factory()->for($project))->create();
        $otherProjectTask = Task::factory()->create(['title' => 'Hidden plans']);

        $this->assertOpenIsRefused(User::factory()->admin()->create(), $project, $visible, $otherProjectTask);
    }

    public function test_open_refuses_a_deleted_task_with_404(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $visible = Task::factory()->for($list)->create();
        $deleted = Task::factory()->for($list)->create(['title' => 'Hidden plans']);
        $deleted->delete();

        $this->assertOpenIsRefused(User::factory()->admin()->create(), $project, $visible, $deleted);
    }

    public function test_close_forgets_the_task_and_dispatches_task_panel_closed(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();

        $component = Livewire::actingAs(User::factory()->admin()->create())
            ->test('tasks.panel', ['project' => $project, 'taskId' => $task->id])
            ->call('close');

        $component
            ->assertSet('taskId', null)
            ->assertSet('isOpen', false)
            ->assertDispatched('task-panel-closed')
            ->assertDontSeeHtml('task-detail-'.$task->id);
    }

    public function test_the_flyout_stays_mounted_when_the_page_refreshes_after_a_task_update(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();

        $page = Livewire::actingAs(User::factory()->admin()->create())
            ->test('pages::projects.show', ['project' => $project, 'task' => $task]);
        $panel = $page->snapshot['memo']['children']['task-panel'] ?? null;

        $page->dispatch('task-updated', taskId: $task->id);

        $this->assertNotNull($panel);
        $this->assertSame($panel, $page->snapshot['memo']['children']['task-panel'] ?? null);
    }

    public function test_the_task_id_cannot_be_set_from_the_browser(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::actingAs(User::factory()->admin()->create())
            ->test('tasks.panel', ['project' => $project])
            ->set('taskId', $task->id);
    }

    /**
     * Assert that opening the refused task is a 404 that leaves the open task in place and dispatches nothing.
     */
    private function assertOpenIsRefused(User $viewer, Project $project, Task $openTask, Task $refusedTask): void
    {
        $component = Livewire::actingAs($viewer)->test('tasks.panel', ['project' => $project, 'taskId' => $openTask->id]);

        $component->call('open', $refusedTask->id)
            ->assertNotFound()
            ->assertNotDispatched('task-panel-opened')
            ->assertDontSee('Hidden plans');

        $panel = Livewire::actingAs($viewer)->test('tasks.panel', ['project' => $project, 'taskId' => $openTask->id]);

        try {
            $panel->instance()->open($refusedTask->id);
            $this->fail('Opening the task should have been refused.');
        } catch (ModelNotFoundException) {
            $this->assertSame($openTask->id, $panel->instance()->taskId);
        }
    }
}
