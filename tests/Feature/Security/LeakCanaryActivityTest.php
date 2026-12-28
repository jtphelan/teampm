<?php

namespace Tests\Feature\Security;

use App\Enums\ActivityCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\Concerns\InteractsWithLeakCanaries;
use Tests\TestCase;

/**
 * The project activity feed and the flyout's task history show the viewer's own side and shared task changes only.
 * They are the one surface where a client or subcontractor sees people they can't see, masked as "Client" or "Team"
 * (the actor of a shared change), so only the masked-chip canary is exempt here.
 */
class LeakCanaryActivityTest extends TestCase
{
    use InteractsWithLeakCanaries, RefreshDatabase;

    #[DataProvider('viewers')]
    public function test_the_activity_page_renders_none_of_the_other_sides_canaries(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $canaries = $this->activityCanaries($fixture, $viewer);

        $response = $this->actingAs($viewer)->get(route('projects.activity', $fixture->project));

        $response->assertOk();
        $this->assertNoCanaries((string) $response->getContent(), $canaries, "{$role}: activity page");

        foreach (['', ...array_map(fn (ActivityCategory $category): string => $category->value, ActivityCategory::cases())] as $category) {
            $page = Livewire::actingAs($viewer)->test('pages::projects.activity', ['project' => $fixture->project])->set('category', $category);

            $this->assertComponentHasNoCanaries($page, $canaries, "{$role}: activity page, category '{$category}'");
        }
    }

    #[DataProvider('viewers')]
    public function test_the_history_of_every_visible_task_renders_none_of_the_other_sides_canaries(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $canaries = $this->activityCanaries($fixture, $viewer);

        foreach ($fixture->visibleTasks($viewer) as $task) {
            $history = Livewire::actingAs($viewer)->test('tasks.history', ['task' => $task])->call('toggle');

            $history->assertSeeHtml('data-test="activity"');
            $this->assertComponentHasNoCanaries($history, $canaries, "{$role}: history of {$task->title}");
        }
    }

    #[DataProvider('viewers')]
    public function test_the_activity_page_shows_the_viewers_own_side_and_masks_the_other_sides_people(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);

        $response = $this->actingAs($viewer)->get(route('projects.activity', $fixture->project));

        $response->assertOk()->assertSee([
            $fixture->sharedTask->title,
            $fixture->ownCommentCanary($viewer),
            $viewer->isClient() ? 'CLIENTSECRET-TASK-FILE.pdf' : 'SUBSECRET-TASK-FILE.pdf',
            'Brand guidelines.pdf',
            'Kickoff notes',
            'Brand',
            'changed the priority',
            $viewer->isClient() ? 'Team' : 'Client',
        ])->assertSeeHtml('data-masked');
    }

    public function test_clients_see_no_time_and_subcontractors_only_their_own_on_tasks_they_can_see(): void
    {
        $fixture = $this->seedLeakCanaryProject();

        $this->actingAs($fixture->client)->get(route('projects.activity', $fixture->project))
            ->assertOk()
            ->assertDontSeeHtml('data-activity-type="time_logged"');

        $subPage = $this->actingAs($fixture->subcontractor)->get(route('projects.activity', $fixture->project))->assertOk();

        $this->assertSame(1, substr_count((string) $subPage->getContent(), 'data-activity-type="time_logged"'));
        $subPage->assertSeeHtml('data-test="activity-minutes">13h 47m<')
            ->assertDontSee(['16h 43m', '1h 35m', '1h 1m']);
    }

    /**
     * Every canary the viewer must never see, except the masked chip this surface shows on purpose.
     *
     * @return array<string, string>
     */
    private function activityCanaries(LeakCanaryProject $fixture, User $viewer): array
    {
        $canaries = $fixture->canariesHiddenFrom($viewer);

        unset($canaries['masked chip of a person the viewer can\'t see']);

        return $canaries;
    }
}
