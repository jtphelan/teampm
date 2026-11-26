<?php

namespace Tests\Feature\MyWork;

use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Database\Factories\TaskFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class MyWorkTasksTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    public function test_groups_the_viewers_assigned_tasks_by_when_they_are_due(): void
    {
        $this->travelTo('2026-11-26 18:00:00');
        $project = Project::factory()->create();
        $viewer = $this->userOfType(UserType::Subcontractor, $project);
        $undated = $this->assignedTo($viewer, $project)->create(['title' => 'Undated task']);
        $later = $this->assignedTo($viewer, $project)->create(['title' => 'Next Monday task', 'due_on' => '2026-11-30']);
        $thisWeek = $this->assignedTo($viewer, $project)->create(['title' => 'Sunday task', 'due_on' => '2026-11-29']);
        $today = $this->assignedTo($viewer, $project)->create(['title' => 'Today task', 'due_on' => '2026-11-26']);
        $overdue = $this->assignedTo($viewer, $project)->create(['title' => 'Yesterday task', 'due_on' => '2026-11-25']);
        $this->taskIn($project)->create(['title' => 'NOT-ASSIGNED-TASK']);

        $response = $this->actingAs($viewer)->get(route('my-work'));

        $response->assertOk()
            ->assertSeeInOrder(['Overdue', 'Yesterday task', 'Today', 'Today task', 'This week', 'Sunday task', 'Later', 'Next Monday task', 'No due date', 'Undated task'])
            ->assertDontSee('NOT-ASSIGNED-TASK');
        $this->assertSame([
            'overdue' => [$overdue->id],
            'today' => [$today->id],
            'this_week' => [$thisWeek->id],
            'later' => [$later->id],
            'no_due_date' => [$undated->id],
        ], $this->bucketedTaskIds(Livewire::actingAs($viewer)->test('pages::my-work')));
    }

    /**
     * Late on Sunday evening in Chicago it is already Monday in UTC.
     *
     * @return array<string, array{string, array<string, list<string>>}>
     */
    public static function timezones(): array
    {
        return [
            'still Sunday in Chicago' => ['America/Chicago', ['today' => ['Sunday task'], 'later' => ['Monday task']]],
            'already Monday in UTC' => ['UTC', ['overdue' => ['Sunday task'], 'today' => ['Monday task']]],
        ];
    }

    /**
     * @param  array<string, list<string>>  $expected
     */
    #[DataProvider('timezones')]
    public function test_buckets_follow_the_viewers_timezone(string $timezone, array $expected): void
    {
        $this->travelTo('2026-11-30 04:30:00');
        $project = Project::factory()->create();
        $viewer = $this->userOfType(UserType::Client, $project);
        $viewer->forceFill(['timezone' => $timezone])->save();
        $this->assignedTo($viewer, $project)->create(['title' => 'Sunday task', 'due_on' => '2026-11-29']);
        $this->assignedTo($viewer, $project)->create(['title' => 'Monday task', 'due_on' => '2026-11-30']);

        $component = Livewire::actingAs($viewer)->test('pages::my-work');

        $this->assertSame($expected, array_map(
            fn (array $ids): array => Task::query()->findMany($ids)->pluck('title')->all(),
            $this->bucketedTaskIds($component),
        ));
    }

    /**
     * @return array<string, array{int, string, bool}>
     */
    public static function overdueCases(): array
    {
        return [
            'incomplete, due yesterday' => [-1, TaskStatus::InProgress->value, true],
            'incomplete, due today' => [0, TaskStatus::InProgress->value, false],
            'completed, due yesterday' => [-1, TaskStatus::Completed->value, false],
        ];
    }

    #[DataProvider('overdueCases')]
    public function test_marks_only_incomplete_tasks_due_before_today_as_overdue(int $dueInDays, string $status, bool $isOverdue): void
    {
        $this->travelTo('2026-11-26 18:00:00');
        $project = Project::factory()->create();
        $viewer = $this->userOfType(UserType::Subcontractor, $project);
        $this->assignedTo($viewer, $project)->create(['due_on' => now()->addDays($dueInDays), 'status' => $status]);

        $component = Livewire::withQueryParams(['status' => 'all'])->actingAs($viewer)->test('pages::my-work');

        $isOverdue
            ? $component->assertSee('data-overdue', false)
            : $component->assertDontSee('data-overdue', false);
    }

    public function test_rows_show_the_project_list_due_date_priority_status_and_assignees(): void
    {
        $this->travelTo('2026-11-26 18:00:00');
        $project = Project::factory()->create(['name' => 'Website relaunch']);
        $viewer = $this->userOfType(UserType::Client, $project);
        $colleague = User::factory()->client($project->company)->create(['name' => 'Casey Colleague']);
        $task = Task::factory()
            ->for(TaskList::factory()->for($project)->create(['name' => 'Design']))
            ->inQualityAssurance()
            ->hasAttached([$viewer, $colleague], [], 'assignees')
            ->create(['title' => 'Homepage hero', 'due_on' => '2026-12-03', 'priority' => 3]);

        $component = Livewire::actingAs($viewer)->test('pages::my-work');

        $component->assertSeeInOrder(['Homepage hero', 'Website relaunch', 'Design', 'Casey Colleague', 'Dec 3', 'High', 'QA'])
            ->assertSee(route('projects.tasks.show', [$project, $task]));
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
    public function test_leaves_out_tasks_lists_projects_and_people_the_viewer_may_not_see(UserType $type): void
    {
        $project = Project::factory()->create();
        $viewer = $this->userOfType($type, $project);
        $hiddenFlag = (string) $type->hiddenFlagColumn();
        $otherSidePerson = $type === UserType::Client
            ? User::factory()->subcontractor()->create(['name' => 'OTHER-SIDE-PERSON'])
            : User::factory()->client($project->company)->create(['name' => 'OTHER-SIDE-PERSON']);
        $admin = User::factory()->admin()->create(['name' => 'Avery Admin']);
        $visible = $this->assignedTo($viewer, $project)->hasAttached([$admin, $otherSidePerson], [], 'assignees')->create(['title' => 'Visible task']);
        $this->assignedTo($viewer, $project)->for($viewer, 'creator')->create(['title' => 'HIDDEN-TASK', $hiddenFlag => true]);
        Task::factory()->for(TaskList::factory()->for($project)->create([$hiddenFlag => true]))->for($viewer, 'creator')->hasAttached($viewer, [], 'assignees')->create(['title' => 'TASK-IN-HIDDEN-LIST']);
        $this->assignedTo($viewer, Project::factory()->create(['name' => 'OTHER-PROJECT']))->for($viewer, 'creator')->create(['title' => 'OTHER-PROJECT-TASK']);

        foreach (['assigned', 'created'] as $tab) {
            $response = $this->actingAs($viewer)->get(route('my-work', ['tab' => $tab, 'status' => 'all']));

            $response->assertOk()
                ->assertDontSee(['HIDDEN-TASK', 'TASK-IN-HIDDEN-LIST', 'OTHER-PROJECT', 'OTHER-SIDE-PERSON'])
                ->assertDontSee('data-masked', false);
        }

        $this->actingAs($viewer)->get(route('my-work'))
            ->assertOk()
            ->assertSee(['Visible task', 'Avery Admin']);
        $this->assertSame([$visible->id], Livewire::actingAs($viewer)->test('pages::my-work')->instance()->tasks->modelKeys());
    }

    public function test_created_by_me_lists_the_tasks_the_viewer_created(): void
    {
        $project = Project::factory()->create();
        $viewer = $this->userOfType(UserType::Client, $project);
        $created = $this->taskIn($project)->for($viewer, 'creator')->hiddenFromSubcontractors()->create(['title' => 'My request']);
        $this->assignedTo($viewer, $project)->create(['title' => 'ASSIGNED-ONLY-TASK']);

        $component = Livewire::withQueryParams(['tab' => 'created'])->actingAs($viewer)->test('pages::my-work');

        $this->assertSame([$created->id], $component->instance()->tasks->modelKeys());
        $component->assertSee('My request')->assertDontSee('ASSIGNED-ONLY-TASK');
        $component->set('tab', 'assigned')->assertSee('ASSIGNED-ONLY-TASK')->assertDontSee('My request');
    }

    public function test_shows_incomplete_tasks_by_default_and_filters_by_status(): void
    {
        $this->travelTo('2026-11-26 18:00:00');
        $project = Project::factory()->create();
        $viewer = $this->userOfType(UserType::Subcontractor, $project);
        $notStarted = $this->assignedTo($viewer, $project)->create();
        $inQualityAssurance = $this->assignedTo($viewer, $project)->inQualityAssurance()->create();
        $completed = $this->assignedTo($viewer, $project)->completed()->create(['title' => 'Done last week', 'due_on' => '2026-11-19']);

        $component = Livewire::actingAs($viewer)->test('pages::my-work');

        $this->assertEqualsCanonicalizing([$notStarted->id, $inQualityAssurance->id], $component->instance()->tasks->modelKeys());
        $this->assertSame([$inQualityAssurance->id], $component->set('status', TaskStatus::QualityAssurance->value)->instance()->tasks->modelKeys());
        $this->assertSame([$completed->id], $component->set('status', TaskStatus::Completed->value)->instance()->tasks->modelKeys());
        $this->assertSame(['earlier' => [$completed->id]], $this->bucketedTaskIds($component));
        $component->assertSeeInOrder(['Earlier', 'Done last week']);
        $this->assertCount(3, $component->set('status', 'all')->instance()->tasks);
    }

    public function test_filters_by_project_offering_only_projects_holding_the_viewers_tasks(): void
    {
        $viewer = User::factory()->admin()->create();
        $website = Project::factory()->create(['name' => 'Website relaunch']);
        $intranet = Project::factory()->create(['name' => 'Intranet']);
        Project::factory()->create(['name' => 'UNRELATED-PROJECT']);
        $websiteTask = $this->assignedTo($viewer, $website)->create();
        $this->assignedTo($viewer, $intranet)->create();

        $component = Livewire::withQueryParams(['project' => (string) $website->id])->actingAs($viewer)->test('pages::my-work');

        $this->assertSame([$websiteTask->id], $component->instance()->tasks->modelKeys());
        $this->assertSame([$intranet->id, $website->id], $component->instance()->projectOptions->modelKeys());
        $component->assertSee(['Website relaunch', 'Intranet'])->assertDontSee('UNRELATED-PROJECT');
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function invalidFilters(): array
    {
        return [
            'unknown tab' => [['tab' => 'everyone']],
            'unknown status' => [['status' => 'archived']],
            'malformed project' => [['project' => '1 or 1=1']],
        ];
    }

    /**
     * @param  array<string, string>  $query
     */
    #[DataProvider('invalidFilters')]
    public function test_falls_back_to_the_defaults_for_values_that_are_not_choices(array $query): void
    {
        $project = Project::factory()->create();
        $viewer = $this->userOfType(UserType::Client, $project);
        $task = $this->assignedTo($viewer, $project)->create();

        $component = Livewire::withQueryParams($query)->actingAs($viewer)->test('pages::my-work');

        $component->assertSet('tab', 'assigned')->assertSet('status', 'incomplete')->assertSet('project', '');
        $this->assertSame([$task->id], $component->instance()->tasks->modelKeys());
    }

    public function test_ignores_a_project_filter_for_a_project_the_viewer_may_not_see(): void
    {
        $project = Project::factory()->create();
        $viewer = $this->userOfType(UserType::Client, $project);
        $foreignProject = Project::factory()->create(['name' => 'FOREIGN-PROJECT']);
        $task = $this->assignedTo($viewer, $project)->create();

        $component = Livewire::withQueryParams(['project' => (string) $foreignProject->id])->actingAs($viewer)->test('pages::my-work');

        $component->assertSet('project', '')->assertDontSee('FOREIGN-PROJECT');
        $this->assertSame([$task->id], $component->instance()->tasks->modelKeys());
    }

    public function test_clearing_filters_after_an_empty_result_restores_the_defaults(): void
    {
        $project = Project::factory()->create();
        $viewer = $this->userOfType(UserType::Client, $project);
        $this->assignedTo($viewer, $project)->create(['title' => 'Open task']);

        $component = Livewire::actingAs($viewer)->test('pages::my-work')
            ->set('status', TaskStatus::Completed->value)
            ->set('project', (string) $project->id)
            ->assertSee('No tasks match these filters.');

        $component->call('clearFilters')
            ->assertSet('status', 'incomplete')
            ->assertSet('project', '')
            ->assertSee('Open task');
    }

    public function test_lists_at_most_two_hundred_tasks_and_says_so(): void
    {
        $project = Project::factory()->create();
        $viewer = $this->userOfType(UserType::Subcontractor, $project);
        $this->assignedTo($viewer, $project)->count(201)->create();

        $component = Livewire::actingAs($viewer)->test('pages::my-work');

        $this->assertSame(200, array_sum(array_map(fn (array $group): int => $group['tasks']->count(), $component->instance()->groups)));
        $component->assertSee('Showing the first 200 tasks.');
    }

    private function assignedTo(User $assignee, Project $project): TaskFactory
    {
        return $this->taskIn($project)->hasAttached($assignee, [], 'assignees');
    }

    private function taskIn(Project $project): TaskFactory
    {
        return Task::factory()->for(TaskList::factory()->for($project));
    }

    /**
     * The ids of the listed tasks, by due bucket.
     *
     * @return array<string, list<int>>
     */
    private function bucketedTaskIds(Testable $component): array
    {
        $buckets = [];

        foreach ($component->instance()->groups as $group) {
            $buckets[$group['bucket']->value] = $group['tasks']->modelKeys();
        }

        return $buckets;
    }
}
