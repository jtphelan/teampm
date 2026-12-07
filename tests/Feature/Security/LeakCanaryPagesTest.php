<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\Concerns\InteractsWithLeakCanaries;
use Tests\TestCase;

/**
 * Release gate: full pages, rendered as a client and as a subcontractor, never carry the other side's canaries. A page
 * response holds every Livewire component's HTML and serialized snapshot, so this covers what the browser receives.
 */
class LeakCanaryPagesTest extends TestCase
{
    use InteractsWithLeakCanaries, RefreshDatabase;

    #[DataProvider('viewers')]
    public function test_project_pages_render_none_of_the_other_sides_canaries(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $urls = [
            'projects index' => route('projects.index'),
            'projects index, archived' => route('projects.index', ['archived' => 1]),
            'project page' => route('projects.show', $fixture->project),
            'project page, every task' => route('projects.show', [$fixture->project, 'incomplete' => 'false']),
            'project files' => route('projects.files', $fixture->project),
            'project notebooks' => route('projects.notebooks.index', $fixture->project),
        ];

        foreach ($fixture->notebooksVisibleTo($viewer) as $title => $notebook) {
            $urls["notebook {$title}"] = route('projects.notebooks.show', [$fixture->project, $notebook]);
        }

        foreach ($fixture->visibleLists($viewer) as $list) {
            $urls["list page {$list->name}"] = route('projects.task-lists.show', [$fixture->project, $list, 'incomplete' => 'false']);
        }

        foreach ($urls as $surface => $url) {
            $response = $this->actingAs($viewer)->get($url);

            $response->assertOk();
            $this->assertNoCanaries((string) $response->getContent(), $fixture->canariesHiddenFrom($viewer), "{$role}: {$surface}");
        }
    }

    #[DataProvider('viewers')]
    public function test_every_visible_task_page_opens_its_flyout_without_the_other_sides_canaries(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);

        foreach ($fixture->visibleTasks($viewer) as $task) {
            $response = $this->actingAs($viewer)->get(route('projects.tasks.show', [$fixture->project, $task]));

            $response->assertOk()->assertSee('data-test="task-detail"', false);
            $this->assertNoCanaries((string) $response->getContent(), $fixture->canariesHiddenFrom($viewer), "{$role}: task page {$task->title}");
        }
    }

    #[DataProvider('viewers')]
    public function test_the_shared_task_page_shows_the_viewers_own_side(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);

        $response = $this->actingAs($viewer)->get(route('projects.tasks.show', [$fixture->project, $fixture->sharedTask]));

        $response->assertOk()->assertSee([
            $fixture->ownDescriptionCanary($viewer),
            $fixture->ownCommentCanary($viewer),
            'Brand guidelines.pdf',
        ]);
    }

    #[DataProvider('viewers')]
    public function test_workspace_pages_render_none_of_the_other_sides_canaries(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $urls = [
            'dashboard' => route('dashboard'),
            'my work' => route('my-work'),
            'profile settings' => route('profile.edit'),
            'appearance settings' => route('appearance.edit'),
        ];

        if ($viewer->isSubcontractor()) {
            $urls['my time'] = route('time.index');
            $urls['my time, previous month'] = route('time.index', ['month' => '2026-10']);
        }

        foreach ($urls as $surface => $url) {
            $response = $this->actingAs($viewer)->get($url);

            $response->assertOk();
            $this->assertNoCanaries((string) $response->getContent(), $fixture->canariesHiddenFrom($viewer), "{$role}: {$surface}");
        }
    }

    #[DataProvider('viewers')]
    public function test_a_task_the_viewer_creates_never_reaches_the_other_side(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $otherSideViewer = $viewer->isClient() ? $fixture->subcontractor : $fixture->client;
        $title = $viewer->isClient() ? 'CLIENTSECRET-NEW-REQUEST' : 'SUBSECRET-NEW-REQUEST';

        Livewire::actingAs($viewer)->test('pages::projects.show', ['project' => $fixture->project])
            ->set("newTaskTitles.{$fixture->sharedList->id}", $title)
            ->call('createTask', $fixture->sharedList->id)
            ->assertHasNoErrors()
            ->assertSee($title);

        $response = $this->actingAs($otherSideViewer)->get(route('projects.show', [$fixture->project, 'incomplete' => 'false']));

        $response->assertOk();
        $this->assertNoCanaries((string) $response->getContent(), $fixture->canariesHiddenFrom($otherSideViewer), "the other side's project page after the {$role} created a task");
    }

    public function test_my_time_lists_the_subcontractors_own_entries_without_hidden_task_titles(): void
    {
        $fixture = $this->seedLeakCanaryProject();

        $response = $this->actingAs($fixture->subcontractor)->get(route('time.index'));

        $response->assertOk()
            ->assertSee(['SUBSECRET-ENTRY: slider build', 'SUBSECRET-ENTRY-ON-HIDDEN-TASK', 'Homepage hero'])
            ->assertDontSee(['CLIENTSECRET-HIDDEN-TASK', 'SUB2-ENTRY-SECRET']);
    }

    #[DataProvider('viewers')]
    public function test_pages_that_do_not_exist_for_the_viewer_return_404_without_canaries(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $urls = [
            'hidden list' => route('projects.task-lists.show', [$fixture->project, $fixture->hiddenList($viewer)]),
            'foreign project' => route('projects.show', $fixture->foreignProject),
            'foreign list' => route('projects.task-lists.show', [$fixture->foreignProject, $fixture->foreignList]),
            'foreign task' => route('projects.tasks.show', [$fixture->foreignProject, $fixture->foreignTask]),
            'foreign project files' => route('projects.files', $fixture->foreignProject),
            'foreign project notebooks' => route('projects.notebooks.index', $fixture->foreignProject),
            'time reports' => route('reports.time'),
            'time report export' => route('reports.time.export'),
        ];

        foreach ($fixture->hiddenTasks($viewer) as $label => $task) {
            $urls[$label] = route('projects.tasks.show', [$fixture->project, $task->id]);
        }

        foreach ($fixture->notebooksHiddenFrom($viewer) as $title => $notebook) {
            $urls["notebook {$title}"] = route('projects.notebooks.show', [$notebook->project_id, $notebook->id]);
        }

        if ($viewer->isClient()) {
            $urls['my time'] = route('time.index');
        }

        foreach ($urls as $surface => $url) {
            $response = $this->actingAs($viewer)->get($url);

            $response->assertNotFound();
            $this->assertNoCanaries((string) $response->getContent(), $fixture->canariesHiddenFrom($viewer), "{$role}: {$surface}");
        }
    }

    #[DataProvider('viewers')]
    public function test_admin_pages_return_404_without_canaries(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);
        $urls = [
            'companies' => route('admin.companies.index'),
            'people' => route('admin.people.index'),
            'tags' => route('admin.tags.index'),
            'foreign project settings' => route('projects.settings', $fixture->foreignProject),
        ];

        foreach ($urls as $surface => $url) {
            $response = $this->actingAs($viewer)->get($url);

            $response->assertNotFound();
            $this->assertNoCanaries((string) $response->getContent(), $fixture->canariesHiddenFrom($viewer), "{$role}: {$surface}");
        }
    }

    #[DataProvider('viewers')]
    public function test_the_settings_of_the_viewers_own_project_are_forbidden_without_canaries(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);

        $response = $this->actingAs($viewer)->get(route('projects.settings', $fixture->project));

        $response->assertForbidden();
        $this->assertNoCanaries((string) $response->getContent(), $fixture->canariesHiddenFrom($viewer), "{$role}: project settings");
    }
}
