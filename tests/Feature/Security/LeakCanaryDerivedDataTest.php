<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\Concerns\InteractsWithLeakCanaries;
use Tests\TestCase;

/**
 * Release gate: numbers and options derived from the data never count what the viewer can't see. Hidden tasks, the
 * trash and the other side's comments and files must not show up in list counts, project progress, row counters,
 * filters or breadcrumb siblings.
 *
 * Each viewer sees the same shape (see InteractsWithLeakCanaries::seedLeakCanaryProject()): the shared list has one
 * open and two completed tasks they can see, plus one completed task hidden from them and one trashed task.
 */
class LeakCanaryDerivedDataTest extends TestCase
{
    use InteractsWithLeakCanaries, RefreshDatabase;

    #[DataProvider('viewers')]
    public function test_project_cards_count_only_the_viewers_tasks(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();

        $response = $this->actingAs($fixture->viewer($role))->get(route('projects.index'));

        $response->assertOk()->assertSee(['Completed tasks: 2 / 4', '50%']);
    }

    #[DataProvider('viewers')]
    public function test_list_badges_and_completed_toggles_count_only_the_viewers_tasks(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        [$sharedList, $ownHiddenList] = $fixture->visibleLists($viewer);

        $response = $this->actingAs($viewer)->get(route('projects.show', $fixture->project));

        $response->assertOk()
            ->assertSee('data-test="task-count-'.$sharedList->id.'">3</span>', false)
            ->assertSee('data-test="task-count-'.$ownHiddenList->id.'">1</span>', false)
            ->assertSee('Show 2 completed tasks');
    }

    public function test_the_task_row_counts_only_the_clients_comments_and_files(): void
    {
        $fixture = $this->seedLeakCanaryProject();

        $response = $this->actingAs($fixture->client)->get(route('projects.show', $fixture->project));

        $response->assertOk()
            ->assertSee('Comments:</span>4', false)
            ->assertSee('Files:</span>3', false);
    }

    public function test_the_task_row_counts_only_the_subcontractors_comments_and_files(): void
    {
        $fixture = $this->seedLeakCanaryProject();

        $response = $this->actingAs($fixture->subcontractor)->get(route('projects.show', $fixture->project));

        $response->assertOk()
            ->assertSee('Comments:</span>5', false)
            ->assertSee('Files:</span>4', false);
    }

    public function test_the_tag_filter_offers_only_tags_of_tasks_the_client_can_see(): void
    {
        $fixture = $this->seedLeakCanaryProject();

        $page = Livewire::actingAs($fixture->client)->test('pages::projects.show', ['project' => $fixture->project]);

        $page->assertSeeInOrder(['Any tag', 'Brand', 'CLIENTSECRET-TAG'])->assertDontSee('SUBSECRET-TAG');
    }

    public function test_the_tag_filter_offers_only_tags_of_tasks_the_subcontractor_can_see(): void
    {
        $fixture = $this->seedLeakCanaryProject();

        $page = Livewire::actingAs($fixture->subcontractor)->test('pages::projects.show', ['project' => $fixture->project]);

        $page->assertSeeInOrder(['Any tag', 'Brand', 'SUBSECRET-TAG'])->assertDontSee('CLIENTSECRET-TAG');
    }

    #[DataProvider('viewers')]
    public function test_a_task_assigned_only_to_the_other_side_counts_as_unassigned(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $otherSidePerson = $viewer->isClient() ? $fixture->subcontractor : $fixture->client;
        $fixture->completedTask->assignees()->sync([$otherSidePerson->id]);

        $page = Livewire::actingAs($viewer)->test('pages::projects.show', ['project' => $fixture->project])
            ->set('incompleteOnly', false)
            ->set('assignee', 'unassigned');

        $page->assertSee('Footer links')->assertDontSee('Homepage hero');
        $this->assertComponentHasNoCanaries($page, $fixture->canariesHiddenFrom($viewer), "{$role}: unassigned filter");
    }

    public function test_breadcrumb_siblings_are_the_tasks_the_client_can_see_in_order(): void
    {
        $fixture = $this->seedLeakCanaryProject();

        $breadcrumbs = Livewire::actingAs($fixture->client)
            ->test('navigation.breadcrumbs', ['project' => $fixture->project, 'task' => $fixture->sharedTask]);

        $breadcrumbs->assertSeeInOrder(['Switch task', 'Homepage hero', 'Footer links', 'CLIENTSECRET-HIDDEN-TASK'])
            ->assertSeeInOrder(['Switch task list', 'Design', 'CLIENTSECRET-HIDDEN-LIST']);
    }

    public function test_breadcrumb_siblings_are_the_tasks_the_subcontractor_can_see_in_order(): void
    {
        $fixture = $this->seedLeakCanaryProject();

        $breadcrumbs = Livewire::actingAs($fixture->subcontractor)
            ->test('navigation.breadcrumbs', ['project' => $fixture->project, 'task' => $fixture->sharedTask]);

        $breadcrumbs->assertSeeInOrder(['Switch task', 'Homepage hero', 'Footer links', 'SUBSECRET-HIDDEN-TASK'])
            ->assertSeeInOrder(['Switch task list', 'Design', 'SUBSECRET-HIDDEN-LIST']);
    }
}
