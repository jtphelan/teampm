<?php

namespace Tests\Feature\Search;

use App\Enums\UserType;
use App\Models\Company;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class SearchPaletteTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    /**
     * @return array<string, array{UserType}>
     */
    public static function nonAdmins(): array
    {
        return [
            'client' => [UserType::Client],
            'subcontractor' => [UserType::Subcontractor],
        ];
    }

    public function test_finds_visible_projects_and_tasks_with_their_project_and_list(): void
    {
        $project = Project::factory()->create(['name' => 'Website Relaunch']);
        $list = TaskList::factory()->for($project)->create(['name' => 'Design']);
        $task = Task::factory()->for($list)->create(['title' => 'Homepage hero']);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);

        $palette = Livewire::actingAs($subcontractor)->test('search.palette')->set('query', 'hero');

        $this->assertSame(['projects' => [], 'tasks' => [$task->id]], $this->results($palette));
        $palette->assertSeeHtml('href="'.route('projects.tasks.show', [$project, $task]).'"')
            ->assertSee('Website Relaunch › Design');

        $palette->set('query', 'relaunch');

        $this->assertSame(['projects' => [$project->id], 'tasks' => []], $this->results($palette));
        $palette->assertSeeHtml('href="'.route('projects.show', $project).'"');
    }

    public function test_task_results_open_through_the_flyout_while_project_results_navigate(): void
    {
        $project = Project::factory()->create(['name' => 'Website Relaunch']);
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['title' => 'Relaunch checklist']);

        $palette = Livewire::actingAs(User::factory()->admin()->create())->test('search.palette')->set('query', 'relaunch');

        $this->assertMatchesRegularExpression('/<a(?=[^>]*data-search-project="'.$project->id.'")(?=[^>]*wire:navigate)[^>]*>/', $palette->html());
        $this->assertMatchesRegularExpression('/<a(?=[^>]*data-search-task="'.$task->id.'")(?=[^>]*x-on:click="click\(\$event, \$el\)")(?![^>]*wire:navigate)[^>]*>/', $palette->html());
    }

    #[DataProvider('nonAdmins')]
    public function test_never_finds_hidden_trashed_or_foreign_tasks_by_title_or_number(UserType $type): void
    {
        $project = Project::factory()->create();
        $viewer = $this->userOfType($type, $project);
        $hiddenList = $type === UserType::Client
            ? TaskList::factory()->for($project)->hiddenFromClients()->create()
            : TaskList::factory()->for($project)->hiddenFromSubcontractors()->create();
        $visibleList = TaskList::factory()->for($project)->create();
        $hiddenTasks = [
            'hidden from the viewer' => ($type === UserType::Client ? Task::factory()->hiddenFromClients() : Task::factory()->hiddenFromSubcontractors())
                ->for($visibleList)->create(['title' => 'Needle hidden']),
            'in a hidden list' => Task::factory()->for($hiddenList)->create(['title' => 'Needle in hidden list']),
            'trashed' => tap(Task::factory()->for($visibleList)->create(['title' => 'Needle trashed']))->delete(),
            'in a foreign project' => Task::factory()->create(['title' => 'Needle foreign']),
        ];

        $palette = Livewire::actingAs($viewer)->test('search.palette')->set('query', 'Needle');

        $this->assertSame(['projects' => [], 'tasks' => []], $this->results($palette));

        foreach ($hiddenTasks as $label => $task) {
            $palette->set('query', '#'.$task->id);

            $this->assertSame(['projects' => [], 'tasks' => []], $this->results($palette), "Task {$label} was found by its number.");
            $palette->assertDontSee('Needle');
        }
    }

    #[DataProvider('nonAdmins')]
    public function test_matches_only_the_description_of_the_viewers_own_side(UserType $type): void
    {
        $project = Project::factory()->create();
        $viewer = $this->userOfType($type, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->create([
            'client_description' => '<p>The client wants a glimmerwing banner.</p>',
            'subcontractor_description' => '<p>Build it with the quillbrook slider.</p>',
        ]);
        [$ownWord, $otherWord] = $type === UserType::Client ? ['glimmerwing', 'quillbrook'] : ['quillbrook', 'glimmerwing'];

        $palette = Livewire::actingAs($viewer)->test('search.palette')->set('query', $ownWord);

        $this->assertSame(['projects' => [], 'tasks' => [$task->id]], $this->results($palette));

        $palette->set('query', $otherWord);

        $this->assertSame(['projects' => [], 'tasks' => []], $this->results($palette));
        $palette->assertSeeHtml('data-test="search-no-results"');
    }

    public function test_admins_match_both_descriptions_and_company_names(): void
    {
        $company = Company::factory()->create(['name' => 'Northwind Traders']);
        $project = Project::factory()->for($company)->create(['name' => 'Website Relaunch']);
        $task = Task::factory()->for(TaskList::factory()->for($project))->create([
            'client_description' => '<p>The client wants a glimmerwing banner.</p>',
            'subcontractor_description' => '<p>Build it with the quillbrook slider.</p>',
        ]);

        $palette = Livewire::actingAs(User::factory()->admin()->create())->test('search.palette');

        $this->assertSame(['projects' => [], 'tasks' => [$task->id]], $this->results($palette->set('query', 'glimmerwing')));
        $this->assertSame(['projects' => [], 'tasks' => [$task->id]], $this->results($palette->set('query', 'quillbrook')));
        $this->assertSame(['projects' => [$project->id], 'tasks' => []], $this->results($palette->set('query', 'Northwind')));
    }

    #[DataProvider('nonAdmins')]
    public function test_only_admins_find_projects_by_company_name(UserType $type): void
    {
        $project = Project::factory()->for(Company::factory()->create(['name' => 'Northwind Traders']))->create(['name' => 'Website Relaunch']);
        $viewer = $this->userOfType($type, $project);

        $palette = Livewire::actingAs($viewer)->test('search.palette')->set('query', 'Northwind');

        $this->assertSame(['projects' => [], 'tasks' => []], $this->results($palette));
    }

    #[DataProvider('nonAdmins')]
    public function test_never_finds_projects_the_viewer_is_not_a_member_of(UserType $type): void
    {
        $viewer = $this->userOfType($type, Project::factory()->create(['name' => 'Website Relaunch']));
        Project::factory()->create(['name' => 'Website Rebrand']);

        $palette = Livewire::actingAs($viewer)->test('search.palette')->set('query', 'Website');

        $this->assertCount(1, $this->results($palette)['projects']);
        $palette->assertSee('Website Relaunch')->assertDontSee('Website Rebrand');
    }

    public function test_a_number_query_puts_that_task_first(): void
    {
        $list = TaskList::factory()->create();
        $named = Task::factory()->for($list)->create(['title' => 'Tagged']);
        $numbered = Task::factory()->for($list)->create(['title' => 'Anything']);
        $named->update(['title' => 'Follow-up to #'.$numbered->id]);

        $palette = Livewire::actingAs(User::factory()->admin()->create())->test('search.palette')->set('query', '#'.$numbered->id);

        $this->assertSame([$numbered->id, $named->id], $this->results($palette)['tasks']);
    }

    public function test_treats_like_wildcards_as_text(): void
    {
        $list = TaskList::factory()->create();
        $percent = Task::factory()->for($list)->create(['title' => 'Reach 100% coverage']);
        $underscore = Task::factory()->for($list)->create(['title' => 'Rename snake_case keys']);
        Task::factory()->for($list)->create(['title' => 'Plain task']);

        $palette = Livewire::actingAs(User::factory()->admin()->create())->test('search.palette');

        $this->assertSame([$percent->id], $this->results($palette->set('query', '%'))['tasks']);
        $this->assertSame([$underscore->id], $this->results($palette->set('query', '_'))['tasks']);
    }

    public function test_matches_descriptions_stored_with_html_entities(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['client_description' => '<p>Plan the R&amp;D budget.</p>']);

        $palette = Livewire::actingAs($client)->test('search.palette')->set('query', 'R&D budget');

        $this->assertSame([$task->id], $this->results($palette)['tasks']);
    }

    public function test_lists_at_most_eight_of_each_kind_with_unfinished_tasks_first(): void
    {
        $company = Company::factory()->create();
        Project::factory()->for($company)->count(9)->create(['name' => 'Roadmap']);
        $list = TaskList::factory()->create();
        $this->travelTo(now()->subDay());
        $open = Task::factory()->for($list)->count(9)->create(['title' => 'Roadmap review']);
        $this->travelBack();
        $completed = Task::factory()->for($list)->completed()->create(['title' => 'Roadmap review']);

        $results = $this->results(Livewire::actingAs(User::factory()->admin()->create())->test('search.palette')->set('query', 'Roadmap'));

        $this->assertCount(8, $results['projects']);
        $this->assertCount(8, $results['tasks']);
        $this->assertNotContains($completed->id, $results['tasks']);
        $this->assertSame([], array_diff($results['tasks'], $open->modelKeys()));
    }

    public function test_a_blank_query_searches_nothing(): void
    {
        Task::factory()->create(['title' => 'Anything at all']);

        $palette = Livewire::actingAs(User::factory()->admin()->create())->test('search.palette')->set('query', '   ');

        $this->assertSame(['projects' => [], 'tasks' => []], $this->results($palette));
        $palette->assertSee(__('Find projects and tasks by name, or a task by its number, like #12.'));
    }

    /**
     * The project and task ids the palette lists, in order.
     *
     * @return array{projects: list<int>, tasks: list<int>}
     */
    private function results(Testable $palette): array
    {
        preg_match_all('/data-search-project="(\d+)"/', $palette->html(), $projects);
        preg_match_all('/data-search-task="(\d+)"/', $palette->html(), $tasks);

        return [
            'projects' => array_map(intval(...), $projects[1]),
            'tasks' => array_map(intval(...), $tasks[1]),
        ];
    }
}
