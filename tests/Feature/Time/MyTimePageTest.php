<?php

namespace Tests\Feature\Time;

use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class MyTimePageTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_lists_the_viewers_entries_for_the_month_by_day_with_totals(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['title' => 'Homepage hero']);
        TimeEntry::factory()->for($task)->for($subcontractor)->create(['spent_on' => '2026-11-30', 'minutes' => 30, 'description' => 'LAST-DAY']);
        TimeEntry::factory()->for($task)->for($subcontractor)->create(['spent_on' => '2026-11-01', 'minutes' => 60, 'description' => 'FIRST-DAY']);
        TimeEntry::factory()->for($task)->for($subcontractor)->nonBillable()->create(['spent_on' => '2026-11-01', 'minutes' => 15, 'description' => 'FIRST-DAY-TOO']);
        TimeEntry::factory()->for($task)->for($subcontractor)->create(['spent_on' => '2026-10-31', 'minutes' => 400, 'description' => 'OCTOBER']);
        TimeEntry::factory()->for($task)->for($subcontractor)->create(['spent_on' => '2026-12-01', 'minutes' => 400, 'description' => 'DECEMBER']);
        TimeEntry::factory()->for($task)->create(['spent_on' => '2026-11-10', 'minutes' => 400, 'description' => 'COLLEAGUE']);

        $this->actingAs($subcontractor)->get(route('time.index'))
            ->assertOk()
            ->assertSeeInOrder(['Month total', '1:45', 'Billable', '1:30'])
            ->assertSeeInOrder(['Monday, November 30', '0:30', 'LAST-DAY', 'Sunday, November 1', '1:15', 'FIRST-DAY-TOO', 'FIRST-DAY'])
            ->assertSee('Homepage hero')
            ->assertDontSee('OCTOBER')
            ->assertDontSee('DECEMBER')
            ->assertDontSee('COLLEAGUE');
    }

    public function test_shows_another_month_from_the_query_string(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $subcontractor = User::factory()->subcontractor()->create();
        TimeEntry::factory()->for($subcontractor)->create(['spent_on' => '2026-10-31', 'minutes' => 45, 'description' => 'OCTOBER']);

        $this->actingAs($subcontractor)->get(route('time.index', ['month' => '2026-10']))
            ->assertOk()
            ->assertSee('October 2026')
            ->assertSee('OCTOBER');
    }

    public function test_the_current_month_follows_the_viewers_timezone(): void
    {
        $this->travelTo('2026-12-01 03:00:00');
        $subcontractor = User::factory()->subcontractor()->create(['timezone' => 'America/Chicago']);

        Livewire::actingAs($subcontractor)->test('pages::time.index')
            ->assertSee('November 2026')
            ->call('openLog')
            ->assertSet('logDate', '2026-11-30');
    }

    public function test_keeps_the_time_but_not_the_name_of_tasks_the_viewer_can_no_longer_see(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->hiddenFromSubcontractors()->create(['title' => 'HIDDEN-TASK']);
        TimeEntry::factory()->for($task)->for($subcontractor)->create(['spent_on' => '2026-11-20', 'minutes' => 50]);

        $this->actingAs($subcontractor)->get(route('time.index'))
            ->assertOk()
            ->assertSee('Task no longer available')
            ->assertSee('0:50')
            ->assertDontSee('HIDDEN-TASK');
    }

    public function test_offers_only_tasks_the_viewer_can_track_time_on(): void
    {
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $list = TaskList::factory()->for($project)->create();
        Task::factory()->for($list)->create(['title' => 'VISIBLE-TASK']);
        Task::factory()->for($list)->hiddenFromSubcontractors()->create(['title' => 'HIDDEN-TASK']);
        Task::factory()->create(['title' => 'OTHER-PROJECT-TASK']);
        Task::factory()->for(TaskList::factory()->for(Project::factory()->archived()->hasAttached($subcontractor, [], 'members')))->create(['title' => 'ARCHIVED-PROJECT-TASK']);

        Livewire::actingAs($subcontractor)->test('pages::time.index')
            ->call('openLog')
            ->assertSee('VISIBLE-TASK')
            ->assertDontSee('HIDDEN-TASK')
            ->assertDontSee('OTHER-PROJECT-TASK')
            ->assertDontSee('ARCHIVED-PROJECT-TASK')
            ->set('taskSearch', 'nothing-matches')
            ->assertDontSee('VISIBLE-TASK');
    }

    public function test_logs_time_on_the_chosen_task(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $task = $this->taskIn($project);

        Livewire::actingAs($subcontractor)->test('pages::time.index')
            ->call('openLog')
            ->set('logTaskId', (string) $task->id)
            ->set('logDate', '2026-11-25')
            ->set('logHours', '2')
            ->set('logBillable', false)
            ->call('saveEntry')
            ->assertHasNoErrors()
            ->assertDispatched('time-logged', taskId: $task->id)
            ->assertSee('2:00');

        $entry = TimeEntry::query()->sole();
        $this->assertSame($task->id, $entry->task_id);
        $this->assertSame($subcontractor->id, $entry->user_id);
        $this->assertSame(120, $entry->minutes);
        $this->assertFalse($entry->billable);
    }

    public function test_refuses_a_task_the_viewer_cannot_see(): void
    {
        $subcontractor = User::factory()->subcontractor()->create();
        $task = Task::factory()->create();

        Livewire::actingAs($subcontractor)->test('pages::time.index')
            ->call('openLog')
            ->set('logTaskId', (string) $task->id)
            ->set('logMinutes', '30')
            ->call('saveEntry')
            ->assertHasErrors(['logTaskId']);

        $this->assertSame(0, TimeEntry::query()->count());
    }

    public function test_edits_and_deletes_only_the_viewers_own_entries(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $subcontractor = User::factory()->subcontractor()->create();
        $entry = TimeEntry::factory()->for($subcontractor)->create(['spent_on' => '2026-11-20', 'minutes' => 30]);
        $colleagues = TimeEntry::factory()->create(['spent_on' => '2026-11-20']);

        $component = Livewire::actingAs($subcontractor)->test('pages::time.index')
            ->call('editEntry', $entry->id)
            ->set('logMinutes', '45')
            ->call('saveEntry')
            ->assertHasNoErrors();

        $this->assertSame(45, $entry->refresh()->minutes);

        $component->call('confirmDelete', $entry->id)->call('deleteEntry');
        $this->assertModelMissing($entry);

        $component->call('editEntry', $colleagues->id)->assertNotFound();
        Livewire::actingAs($subcontractor)->test('pages::time.index')->call('confirmDelete', $colleagues->id)->assertNotFound();
        $this->assertModelExists($colleagues);
    }

    public function test_refreshes_when_a_timer_stops_elsewhere_on_the_page(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $subcontractor = User::factory()->subcontractor()->create();
        $component = Livewire::actingAs($subcontractor)->test('pages::time.index')->assertDontSee('FROM-TIMER');

        TimeEntry::factory()->for($subcontractor)->create(['spent_on' => '2026-11-26', 'description' => 'FROM-TIMER']);

        $component->dispatch('timer-changed')->assertSee('FROM-TIMER');
    }

    public function test_admins_see_their_own_time_only(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $admin = $this->userOfType(UserType::Admin);
        TimeEntry::factory()->for($admin)->create(['spent_on' => '2026-11-20', 'description' => 'ADMIN-OWN']);
        TimeEntry::factory()->create(['spent_on' => '2026-11-20', 'description' => 'SUBCONTRACTOR-ENTRY']);

        $this->actingAs($admin)->get(route('time.index'))
            ->assertOk()
            ->assertSee('ADMIN-OWN')
            ->assertDontSee('SUBCONTRACTOR-ENTRY');
    }
}
