<?php

namespace Tests\Feature\Security;

use App\Enums\TaskStatus;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\Concerns\InteractsWithLeakCanaries;
use Tests\TestCase;

/**
 * Release gate: the dashboard and My Work, rendered as a client and as a subcontractor, never carry the other side's
 * canaries: not in the page HTML, nor in the components' snapshots and effects, on either My Work tab under any status
 * or project filter.
 */
class LeakCanaryDashboardTest extends TestCase
{
    use InteractsWithLeakCanaries, RefreshDatabase;

    /**
     * Every My Work status filter.
     *
     * @var list<string>
     */
    private const array STATUSES = ['incomplete', 'all', 'not_started', 'in_progress', 'qa', 'completed'];

    #[DataProvider('viewers')]
    public function test_the_dashboard_renders_none_of_the_other_sides_canaries(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $this->star($fixture->project, $viewer);
        $canaries = $fixture->canariesHiddenFrom($viewer);

        $response = $this->actingAs($viewer)->get(route('dashboard'));

        $response->assertOk();
        $this->assertNoCanaries((string) $response->getContent(), $canaries, "{$role}: dashboard page");
        $this->assertComponentHasNoCanaries(Livewire::actingAs($viewer)->test('pages::dashboard'), $canaries, "{$role}: dashboard component");
    }

    #[DataProvider('viewers')]
    public function test_the_dashboard_shows_the_viewers_own_side(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $this->star($fixture->project, $viewer);

        $response = $this->actingAs($viewer)->get(route('dashboard'));

        $response->assertOk()->assertSee([
            $fixture->sharedTask->title,
            $fixture->ownNotifiedComment($viewer)->body_text,
            $fixture->project->name,
            '2 open tasks',
        ]);
    }

    public function test_the_subcontractors_dashboard_shows_their_own_time_and_a_timer_on_a_hidden_task_without_its_title(): void
    {
        $fixture = $this->seedLeakCanaryProject();

        $response = $this->actingAs($fixture->subcontractor)->get(route('dashboard'));

        $response->assertOk()
            ->assertSeeInOrder(['My time this week', '15:22', 'Timer running'])
            ->assertDontSee($fixture->taskHiddenFromSubcontractors->title);
    }

    #[DataProvider('viewers')]
    public function test_my_work_pages_render_none_of_the_other_sides_canaries_on_either_tab(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $canaries = $fixture->canariesHiddenFrom($viewer);

        foreach (['assigned', 'created'] as $tab) {
            foreach (self::STATUSES as $status) {
                $response = $this->actingAs($viewer)->get(route('my-work', ['tab' => $tab, 'status' => $status]));

                $response->assertOk();
                $this->assertNoCanaries((string) $response->getContent(), $canaries, "{$role}: my work, {$tab}, {$status}");
            }

            foreach (['own project' => $fixture->project, 'foreign project' => $fixture->foreignProject] as $label => $project) {
                $response = $this->actingAs($viewer)->get(route('my-work', ['tab' => $tab, 'status' => 'all', 'project' => $project->id]));

                $response->assertOk();
                $this->assertNoCanaries((string) $response->getContent(), $canaries, "{$role}: my work, {$tab}, filtered by the {$label}");
            }
        }
    }

    #[DataProvider('viewers')]
    public function test_the_my_work_component_holds_no_canaries_under_any_tab_and_filter(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $canaries = $fixture->canariesHiddenFrom($viewer);
        $page = Livewire::actingAs($viewer)->test('pages::my-work');

        foreach (['assigned', 'created'] as $tab) {
            foreach (self::STATUSES as $status) {
                $page->set('tab', $tab)->set('status', $status);

                $this->assertComponentHasNoCanaries($page, $canaries, "{$role}: my work component, {$tab}, {$status}");
            }

            $page->set('status', 'all')->set('project', (string) $fixture->foreignProject->id);

            $page->assertSet('project', '');
            $this->assertComponentHasNoCanaries($page, $canaries, "{$role}: my work component, {$tab}, filtered by the foreign project");
        }
    }

    #[DataProvider('viewers')]
    public function test_my_work_lists_the_viewers_own_visible_tasks_on_both_tabs(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);

        $this->actingAs($viewer)->get(route('my-work'))
            ->assertOk()
            ->assertSee($fixture->sharedTask->title);
        $this->actingAs($viewer)->get(route('my-work', ['tab' => 'created', 'status' => TaskStatus::Completed->value]))
            ->assertOk()
            ->assertSee($this->ownRequest($fixture, $viewer)->title);
    }

    private function star(Project $project, User $viewer): void
    {
        $project->members()->updateExistingPivot($viewer->id, ['starred_at' => now()]);
    }

    /**
     * The task the viewer created in the fixture, which stays hidden from the other side.
     */
    private function ownRequest(LeakCanaryProject $fixture, User $viewer): Task
    {
        return $viewer->isClient() ? $fixture->taskHiddenFromSubcontractors : $fixture->taskHiddenFromClients;
    }
}
