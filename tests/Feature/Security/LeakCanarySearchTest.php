<?php

namespace Tests\Feature\Security;

use App\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\Concerns\InteractsWithLeakCanaries;
use Tests\TestCase;

/**
 * Release gate: the global search palette is no existence oracle. Searching for anything a client or subcontractor
 * must not see (the other side's text, hidden or trashed tasks, another company's project, a hidden task's number)
 * finds nothing, and the palette's HTML, snapshot and effects carry no canary apart from the viewer's own query.
 */
class LeakCanarySearchTest extends TestCase
{
    use InteractsWithLeakCanaries, RefreshDatabase;

    #[DataProvider('viewers')]
    public function test_searching_for_each_canary_hidden_from_the_viewer_finds_nothing(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $canaries = $fixture->canariesHiddenFrom($viewer);
        $textCanaries = array_diff_key($canaries, $fixture->recordCanariesHiddenFrom($viewer));
        $palette = Livewire::actingAs($viewer)->test('search.palette');

        foreach ($textCanaries as $label => $canary) {
            $palette->set('query', $canary);

            $this->assertSame([], $this->resultMarkers($palette), "{$role}: a search for the {$label} found something.");
            $this->assertPaletteHasNoCanaries($palette, $canaries, $canary, "{$role}: search for the {$label}");
        }
    }

    #[DataProvider('viewers')]
    public function test_searching_for_a_hidden_tasks_number_finds_nothing(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $palette = Livewire::actingAs($viewer)->test('search.palette');

        foreach ([...$fixture->hiddenTasks($viewer), 'foreign task' => $fixture->foreignTask] as $label => $task) {
            $query = '#'.$task->id;
            $palette->set('query', $query);

            $this->assertSame([], $this->resultMarkers($palette), "{$role}: a search for the number of the {$label} found it.");
            $this->assertPaletteHasNoCanaries($palette, $fixture->canariesHiddenFrom($viewer), $query, "{$role}: search for the number of the {$label}");
        }
    }

    #[DataProvider('viewers')]
    public function test_searching_for_the_other_sides_description_text_finds_nothing(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $otherSidePhrase = $viewer->isClient() ? 'build it as a responsive slider' : 'the hero should feel friendly';

        $palette = Livewire::actingAs($viewer)->test('search.palette')->set('query', $otherSidePhrase);

        $this->assertSame([], $this->resultMarkers($palette));
        $this->assertComponentHasNoCanaries($palette, $fixture->canariesHiddenFrom($viewer), "{$role}: search for the other side's description");
    }

    #[DataProvider('viewers')]
    public function test_searching_for_the_viewers_own_description_finds_their_tasks(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);

        $palette = Livewire::actingAs($viewer)->test('search.palette')->set('query', $fixture->ownDescriptionCanary($viewer));

        $this->assertSame($this->taskMarkers($fixture->sharedTask, $fixture->completedTask), $this->resultMarkers($palette));
        $this->assertPaletteHasNoCanaries($palette, $fixture->canariesHiddenFrom($viewer), $fixture->ownDescriptionCanary($viewer), "{$role}: search for their own description");
    }

    public function test_admins_find_tasks_by_either_sides_description(): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $palette = Livewire::actingAs($fixture->admin)->test('search.palette');

        foreach ([LeakCanaryProject::CLIENT_ONLY['client description'], LeakCanaryProject::SUBCONTRACTOR_ONLY['subcontractor description']] as $canary) {
            $palette->set('query', $canary);

            $this->assertSame($this->taskMarkers($fixture->sharedTask, $fixture->completedTask), $this->resultMarkers($palette), "Admins should find {$canary}.");
        }
    }

    /**
     * @return list<string>
     */
    private function taskMarkers(Task ...$tasks): array
    {
        return array_map(fn (Task $task): string => 'data-search-task="'.$task->id.'"', $tasks);
    }

    /**
     * The result markers (data-search-project and data-search-task) in the palette's HTML.
     *
     * @return list<string>
     */
    private function resultMarkers(Testable $palette): array
    {
        preg_match_all('/data-search-(?:project|task)="\d+"/', $palette->html(), $matches);

        return $matches[0];
    }

    /**
     * Assert that the palette's HTML, snapshot and effects carry no canary once the viewer's own query, which the
     * palette echoes back, is taken out.
     *
     * @param  array<string, string>  $canaries
     */
    private function assertPaletteHasNoCanaries(Testable $palette, array $canaries, string $query, string $surface): void
    {
        $withoutQuery = fn (string $haystack): string => str_ireplace($query, '', $haystack);

        $this->assertNoCanaries($withoutQuery($palette->html()), $canaries, "{$surface} (HTML and embedded snapshot)");
        $this->assertNoCanaries($withoutQuery((string) json_encode($palette->snapshot)), $canaries, "{$surface} (snapshot)");
        $this->assertNoCanaries($withoutQuery((string) json_encode($palette->effects)), $canaries, "{$surface} (effects)");
    }
}
