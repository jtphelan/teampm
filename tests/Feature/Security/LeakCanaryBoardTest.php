<?php

namespace Tests\Feature\Security;

use App\Enums\TaskStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\Concerns\InteractsWithLeakCanaries;
use Tests\TestCase;

/**
 * Release gate: the project board (?view=board), rendered as a client and as a subcontractor, never carries the other
 * side's canaries: not in its cards, column counts or links, its snapshot, or the effects of a drag.
 */
class LeakCanaryBoardTest extends TestCase
{
    use InteractsWithLeakCanaries, RefreshDatabase;

    #[DataProvider('viewers')]
    public function test_board_pages_render_none_of_the_other_sides_canaries(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $urls = ['project board' => route('projects.show', [$fixture->project, 'view' => 'board'])];

        foreach ($fixture->visibleLists($viewer) as $list) {
            $urls["list board {$list->name}"] = route('projects.task-lists.show', [$fixture->project, $list, 'view' => 'board']);
        }

        foreach ($fixture->visibleTasks($viewer) as $task) {
            $urls["board behind the flyout of {$task->title}"] = route('projects.tasks.show', [$fixture->project, $task, 'view' => 'board']);
        }

        foreach ($urls as $surface => $url) {
            $response = $this->actingAs($viewer)->get($url);

            $response->assertOk()->assertSee('data-test="task-board"', false);
            $this->assertNoCanaries((string) $response->getContent(), $fixture->canariesHiddenFrom($viewer), "{$role}: {$surface}");
        }
    }

    #[DataProvider('viewers')]
    public function test_the_board_shows_a_card_for_every_task_the_viewer_may_see(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $board = $this->board($viewer, $fixture);

        foreach ($fixture->visibleTasks($viewer) as $task) {
            $board->assertSeeHtml('data-task-card="'.$task->id.'"');
        }
    }

    #[DataProvider('viewers')]
    public function test_the_board_component_holds_no_canaries_under_any_filter(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $canaries = $fixture->canariesHiddenFrom($viewer);
        $otherSideTag = $viewer->isClient() ? $fixture->subcontractorTag : $fixture->clientTag;
        $board = $this->board($viewer, $fixture);

        $this->assertComponentHasNoCanaries($board, $canaries, "{$role}: board");

        foreach ([
            'completed tasks (ignored on the board)' => ['status', TaskStatus::Completed->value],
            'unassigned tasks' => ['assignee', 'unassigned'],
            'tasks assigned to the viewer' => ['assignee', 'me'],
            'a search for the canary token' => ['search', 'SECRET'],
            'the other side\'s tag' => ['tag', (string) $otherSideTag->id],
        ] as $filter => [$property, $value]) {
            $board->set($property, $value);

            $this->assertComponentHasNoCanaries($board, $canaries, "{$role}: board filtered by {$filter}");

            $board->call('clearFilters');
        }
    }

    #[DataProvider('viewers')]
    public function test_board_moves_leak_no_canaries_whether_allowed_or_refused(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $canaries = $fixture->canariesHiddenFrom($viewer);
        $board = $this->board($viewer, $fixture);

        foreach ([TaskStatus::InProgress, TaskStatus::Completed, TaskStatus::NotStarted] as $status) {
            $board->call('moveTaskOnBoard', $fixture->sharedTask->id, 0, $status->value);

            $this->assertComponentHasNoCanaries($board, $canaries, "{$role}: board after moving the shared task to {$status->label()}");
        }
    }

    #[DataProvider('viewers')]
    public function test_board_moves_of_hidden_and_foreign_tasks_get_404_and_change_nothing(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);

        foreach ([...$fixture->hiddenTasks($viewer), 'foreign task' => $fixture->foreignTask] as $label => $task) {
            $statusBefore = $task->status;

            $board = $this->board($viewer, $fixture)->call('moveTaskOnBoard', $task->id, 0, TaskStatus::InProgress->value);

            $board->assertNotFound();
            $this->assertNoCanaries((string) json_encode($board->effects), $fixture->canariesHiddenFrom($viewer), "{$role}: board move of the {$label}");
            $this->assertSame($statusBefore, $task->refresh()->status, "{$role}: the {$label} kept its status");
        }
    }

    private function board(User $viewer, LeakCanaryProject $fixture): Testable
    {
        return Livewire::withQueryParams(['view' => 'board'])
            ->actingAs($viewer)
            ->test('pages::projects.show', ['project' => $fixture->project]);
    }
}
