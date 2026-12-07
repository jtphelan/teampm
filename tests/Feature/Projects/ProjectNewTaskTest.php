<?php

namespace Tests\Feature\Projects;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class ProjectNewTaskTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    private function modal(User $viewer, Project $project): Testable
    {
        return Livewire::actingAs($viewer)->test('projects.new-task', ['project' => $project]);
    }

    /**
     * A project with one list and a named admin, client and subcontractor on it.
     *
     * @return array{project: Project, list: TaskList, admin: User, client: User, subcontractor: User}
     */
    private function project(): array
    {
        $project = Project::factory()->create();
        $client = User::factory()->client($project->company)->create(['name' => 'Casey Client']);
        $subcontractor = User::factory()->subcontractor()->create(['name' => 'Sam Subcontractor']);
        $project->members()->attach([$client->id, $subcontractor->id]);

        return [
            'project' => $project,
            'list' => TaskList::factory()->for($project)->create(['name' => 'Launch prep']),
            'admin' => User::factory()->admin()->create(['name' => 'Avery Admin']),
            'client' => $client,
            'subcontractor' => $subcontractor,
        ];
    }

    public function test_project_page_opens_the_modal_from_each_lists_plus_button(): void
    {
        ['project' => $project, 'list' => $list, 'client' => $client] = $this->project();

        $this->actingAs($client)
            ->get(route('projects.show', $project))
            ->assertOk()
            ->assertSee('data-test="new-task-'.$list->id.'"', false)
            ->assertSee("\$dispatch('new-task', { listId: {$list->id} })", false)
            ->assertSee('data-test="new-task-form"', false);
    }

    public function test_admin_creates_a_task_with_both_descriptions_and_every_field(): void
    {
        ['project' => $project, 'list' => $list, 'admin' => $admin, 'subcontractor' => $subcontractor] = $this->project();
        $tag = Tag::factory()->create(['name' => 'Video']);

        $this->modal($admin, $project)
            ->call('start', $list->id)
            ->assertSee(['Launch prep', 'Client description', 'Subcontractor description', 'Hide from clients', 'Hide from subcontractors', 'Casey Client', 'Sam Subcontractor', 'Video'])
            ->assertSet('status', TaskStatus::NotStarted->value)
            ->set('title', 'Shoot the video')
            ->set('clientDescription', '<p>What the client sees</p>')
            ->set('subcontractorDescription', '<p>What the crew sees</p>')
            ->set('status', TaskStatus::InProgress->value)
            ->set('priority', (string) TaskPriority::High->value)
            ->set('dueOn', '2026-12-24')
            ->set('assigneeIds', [(string) $subcontractor->id])
            ->set('tagIds', [(string) $tag->id])
            ->set('hiddenFromClients', true)
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('task-updated')
            ->assertSet('title', '')
            ->assertSet('listId', null);

        $task = Task::query()->sole();
        $this->assertSame('Shoot the video', $task->title);
        $this->assertSame('<p>What the client sees</p>', $task->client_description);
        $this->assertSame('<p>What the crew sees</p>', $task->subcontractor_description);
        $this->assertSame(TaskStatus::InProgress, $task->status);
        $this->assertSame(TaskPriority::High, $task->priority);
        $this->assertSame('2026-12-24', $task->due_on?->toDateString());
        $this->assertTrue($task->hidden_from_clients);
        $this->assertFalse($task->hidden_from_subcontractors);
        $this->assertSame([$subcontractor->id], $task->assignees()->pluck('users.id')->all());
        $this->assertSame([$tag->id], $task->tags()->pluck('tags.id')->all());
        $this->assertSame($list->id, $task->task_list_id);
    }

    public function test_new_task_defaults_to_not_started(): void
    {
        ['project' => $project, 'list' => $list, 'admin' => $admin] = $this->project();

        $this->modal($admin, $project)
            ->call('start', $list->id)
            ->set('title', 'Defaults')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(TaskStatus::NotStarted, Task::query()->sole()->status);
    }

    public function test_client_form_has_only_the_client_side_and_nobody_from_the_subcontractor_side(): void
    {
        ['project' => $project, 'list' => $list, 'client' => $client] = $this->project();
        User::factory()->admin()->create(['name' => 'Avery Admin']);

        $this->modal($client, $project)
            ->call('start', $list->id)
            ->assertSee(['Description', 'Assignees', 'Due date', 'Priority', 'Tags', 'Avery Admin', 'Casey Client'])
            ->assertDontSee('Sam Subcontractor')
            ->assertDontSee('Subcontractor description')
            ->assertDontSee('description-toggle')
            ->assertDontSee('Status')
            ->assertDontSee('Hide from');
    }

    public function test_subcontractor_form_offers_unfinished_statuses_and_nobody_from_the_client_side(): void
    {
        ['project' => $project, 'list' => $list, 'subcontractor' => $subcontractor] = $this->project();

        $this->modal($subcontractor, $project)
            ->call('start', $list->id)
            ->assertSee(['Description', 'Assignees', 'Status', 'Not started', 'In progress', 'QA', 'Tags', 'Sam Subcontractor'])
            ->assertDontSee('Casey Client')
            ->assertDontSee('Client description')
            ->assertDontSee('description-toggle')
            ->assertDontSee('Completed')
            ->assertDontSee('Priority')
            ->assertDontSee('Due date')
            ->assertDontSee('Hide from');
    }

    public function test_client_saves_a_task_hidden_from_subcontractors_without_the_fields_they_may_not_set(): void
    {
        ['project' => $project, 'list' => $list, 'admin' => $admin, 'client' => $client] = $this->project();

        $this->modal($client, $project)
            ->call('start', $list->id)
            ->set('title', 'New homepage banner')
            ->set('clientDescription', '<p>Bigger logo</p>')
            ->set('subcontractorDescription', '<p>Injected</p>')
            ->set('status', TaskStatus::Completed->value)
            ->set('priority', (string) TaskPriority::Low->value)
            ->set('dueOn', '2026-12-31')
            ->set('assigneeIds', [(string) $admin->id])
            ->set('hiddenFromClients', true)
            ->call('save')
            ->assertHasNoErrors();

        $task = Task::query()->sole();
        $this->assertSame('<p>Bigger logo</p>', $task->client_description);
        $this->assertNull($task->subcontractor_description);
        $this->assertSame(TaskStatus::NotStarted, $task->status);
        $this->assertSame(TaskPriority::Low, $task->priority);
        $this->assertSame('2026-12-31', $task->due_on?->toDateString());
        $this->assertFalse($task->hidden_from_clients);
        $this->assertTrue($task->hidden_from_subcontractors);
        $this->assertSame([$admin->id], $task->assignees()->pluck('users.id')->all());
    }

    public function test_client_cannot_assign_a_subcontractor_by_forging_the_id(): void
    {
        ['project' => $project, 'list' => $list, 'client' => $client, 'subcontractor' => $subcontractor] = $this->project();

        $this->modal($client, $project)
            ->call('start', $list->id)
            ->set('title', 'Sneaky')
            ->set('assigneeIds', [(string) $subcontractor->id])
            ->call('save')
            ->assertHasErrors(['assignees'])
            ->assertSee('Choose people who can be assigned to this task.')
            ->assertDontSee('Sam Subcontractor');

        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_hiding_the_task_from_clients_unselects_client_assignees(): void
    {
        ['project' => $project, 'list' => $list, 'admin' => $admin, 'client' => $client, 'subcontractor' => $subcontractor] = $this->project();

        $this->modal($admin, $project)
            ->call('start', $list->id)
            ->set('assigneeIds', [(string) $client->id, (string) $subcontractor->id])
            ->set('hiddenFromClients', true)
            ->assertSet('assigneeIds', [(string) $subcontractor->id])
            ->assertDontSee('Casey Client');
    }

    public function test_hides_a_list_the_viewer_cannot_see(): void
    {
        ['project' => $project, 'client' => $client] = $this->project();
        $hiddenList = TaskList::factory()->for($project)->hiddenFromClients()->create();
        $otherProjectList = TaskList::factory()->create();

        $this->modal($client, $project)->call('start', $hiddenList->id)->assertNotFound();
        $this->modal($client, $project)->call('start', $otherProjectList->id)->assertNotFound();
    }

    public function test_hides_the_modal_from_a_viewer_of_another_project(): void
    {
        ['project' => $project] = $this->project();

        Livewire::actingAs($this->userOfType(UserType::Client))
            ->test('projects.new-task', ['project' => $project])
            ->assertNotFound();
    }
}
