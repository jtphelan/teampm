<?php

namespace Tests\Feature\Pages\Projects;

use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class ProjectShowPageTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $task = Task::factory()->create();

        $this->get(route('projects.show', $task->project_id))->assertRedirect(route('login'));
        $this->get(route('projects.task-lists.show', [$task->project_id, $task->task_list_id]))->assertRedirect(route('login'));
        $this->get(route('projects.tasks.show', [$task->project_id, $task]))->assertRedirect(route('login'));
    }

    /**
     * @return array<string, array{UserType}>
     */
    public static function memberTypes(): array
    {
        return [
            'admin' => [UserType::Admin],
            'client' => [UserType::Client],
            'subcontractor' => [UserType::Subcontractor],
        ];
    }

    #[DataProvider('memberTypes')]
    public function test_members_and_admins_can_open_the_project_list_and_task_pages(UserType $type): void
    {
        $project = Project::factory()->create(['name' => 'Harbour Rebuild']);
        $list = TaskList::factory()->for($project)->create(['name' => 'Launch prep']);
        $task = Task::factory()->for($list)->create(['title' => 'Draft the press release']);
        $user = $type === UserType::Admin ? $this->userOfType($type) : $this->userOfType($type, $project);

        $this->actingAs($user);

        $this->get(route('projects.show', $project))->assertOk()->assertSee('Harbour Rebuild');
        $this->get(route('projects.task-lists.show', [$project, $list]))->assertOk()->assertSee('Launch prep');
        $this->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertSee('Draft the press release');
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
    public function test_non_members_get_404_on_every_project_page(UserType $type): void
    {
        $task = Task::factory()->create();

        $this->actingAs($this->userOfType($type));

        $this->get(route('projects.show', $task->project_id))->assertNotFound();
        $this->get(route('projects.task-lists.show', [$task->project_id, $task->task_list_id]))->assertNotFound();
        $this->get(route('projects.tasks.show', [$task->project_id, $task]))->assertNotFound();
    }

    public function test_client_gets_404_for_a_task_hidden_from_clients(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->hiddenFromClients()->create();

        $this->actingAs($this->userOfType(UserType::Client, $project))
            ->get(route('projects.tasks.show', [$project, $task]))
            ->assertNotFound();
    }

    public function test_subcontractor_gets_404_for_a_task_hidden_from_subcontractors(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->hiddenFromSubcontractors()->create();

        $this->actingAs($this->userOfType(UserType::Subcontractor, $project))
            ->get(route('projects.tasks.show', [$project, $task]))
            ->assertNotFound();
    }

    public function test_client_gets_404_for_a_hidden_list_and_the_tasks_inside_it(): void
    {
        $project = Project::factory()->create();
        $hiddenList = TaskList::factory()->for($project)->hiddenFromClients()->create();
        $task = Task::factory()->for($hiddenList)->create();

        $this->actingAs($this->userOfType(UserType::Client, $project));

        $this->get(route('projects.task-lists.show', [$project, $hiddenList]))->assertNotFound();
        $this->get(route('projects.tasks.show', [$project, $task]))->assertNotFound();
    }

    public function test_subcontractor_gets_404_for_a_list_hidden_from_subcontractors(): void
    {
        $project = Project::factory()->create();
        $hiddenList = TaskList::factory()->for($project)->hiddenFromSubcontractors()->create();

        $this->actingAs($this->userOfType(UserType::Subcontractor, $project))
            ->get(route('projects.task-lists.show', [$project, $hiddenList]))
            ->assertNotFound();
    }

    public function test_a_task_or_list_from_another_project_gets_404_even_for_admins(): void
    {
        $project = Project::factory()->create();
        $otherTask = Task::factory()->create();

        $this->actingAs(User::factory()->admin()->create());

        $this->get(route('projects.tasks.show', [$project, $otherTask]))->assertNotFound();
        $this->get(route('projects.task-lists.show', [$project, $otherTask->task_list_id]))->assertNotFound();
    }

    public function test_a_deleted_task_gets_404(): void
    {
        $task = Task::factory()->create();
        $task->delete();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('projects.tasks.show', [$task->project_id, $task]))
            ->assertNotFound();
    }

    public function test_a_task_url_renders_the_page_with_the_flyout_open_on_that_task(): void
    {
        $task = Task::factory()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('projects.tasks.show', [$task->project_id, $task]))
            ->assertOk()
            ->assertSee('data-modal="task-panel"', false)
            ->assertSee('wire:key="task-detail-'.$task->id.'"', false)
            ->assertSee('&quot;isOpen&quot;:true', false);
    }

    public function test_the_project_url_renders_the_flyout_closed_and_empty(): void
    {
        $task = Task::factory()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('projects.show', $task->project_id))
            ->assertOk()
            ->assertSee('data-modal="task-panel"', false)
            ->assertDontSee('task-detail-', false)
            ->assertSee('&quot;isOpen&quot;:false', false);
    }

    public function test_breadcrumbs_render_in_the_layout_top_bar(): void
    {
        $task = Task::factory()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('projects.tasks.show', [$task->project_id, $task]))
            ->assertSeeInOrder([
                'data-test="top-bar"',
                'data-test="breadcrumbs"',
                'data-test="notifications-bell"',
                'data-modal="task-panel"',
            ], false);
    }
}
