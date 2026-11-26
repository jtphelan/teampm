<?php

namespace Tests\Feature\Dashboard;

use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\TimeEntry;
use App\Models\Timer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class DashboardTimeTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    public function test_admins_see_everyones_time_this_week_and_the_billable_part(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $admin = User::factory()->admin()->create(['timezone' => 'UTC']);
        $task = Task::factory()->create();
        $trashedTask = Task::factory()->create();
        TimeEntry::factory()->for($task)->create(['spent_on' => '2026-11-23', 'minutes' => 60]);
        TimeEntry::factory()->for($task)->nonBillable()->create(['spent_on' => '2026-11-29', 'minutes' => 30]);
        TimeEntry::factory()->for($task)->for($admin)->create(['spent_on' => '2026-11-26', 'minutes' => 45]);
        TimeEntry::factory()->for($task)->create(['spent_on' => '2026-11-22', 'minutes' => 600]);
        TimeEntry::factory()->for($task)->create(['spent_on' => '2026-11-30', 'minutes' => 600]);
        TimeEntry::factory()->for($trashedTask)->create(['spent_on' => '2026-11-26', 'minutes' => 600]);
        $trashedTask->delete();

        $response = $this->actingAs($admin)->get(route('dashboard'));

        $response->assertOk()
            ->assertSeeInOrder(['Time this week', 'Everyone, Nov 23 – Nov 29', 'Total', '2:15', 'Billable', '1:45'])
            ->assertSee(route('reports.time'))
            ->assertDontSee('data-test="own-time"', false);
    }

    public function test_subcontractors_see_only_their_own_time_this_week_on_their_calendar(): void
    {
        $this->travelTo('2026-11-30 03:00:00');
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $subcontractor->forceFill(['timezone' => 'America/Chicago'])->save();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();
        $hiddenTask = Task::factory()->for(TaskList::factory()->for($project))->hiddenFromSubcontractors()->create();
        TimeEntry::factory()->for($task)->for($subcontractor)->create(['spent_on' => '2026-11-23', 'minutes' => 60]);
        TimeEntry::factory()->for($task)->for($subcontractor)->nonBillable()->create(['spent_on' => '2026-11-29', 'minutes' => 15]);
        TimeEntry::factory()->for($hiddenTask)->for($subcontractor)->create(['spent_on' => '2026-11-25', 'minutes' => 30]);
        TimeEntry::factory()->for($task)->for($subcontractor)->create(['spent_on' => '2026-11-30', 'minutes' => 600]);
        TimeEntry::factory()->for($task)->for($subcontractor)->create(['spent_on' => '2026-11-22', 'minutes' => 600]);
        TimeEntry::factory()->for($task)->create(['spent_on' => '2026-11-25', 'minutes' => 600]);

        $component = Livewire::actingAs($subcontractor)->test('pages::dashboard');

        $this->assertSame(['minutes' => 105, 'billable_minutes' => 90], $component->instance()->ownTime);
        $this->assertNull($component->instance()->teamTime);
        $component->assertSeeInOrder(['My time this week', 'Nov 23 – Nov 29', '1:45'])
            ->assertSee(route('time.index'))
            ->assertDontSee('data-test="team-time"', false)
            ->assertDontSee(route('reports.time'));
    }

    public function test_subcontractors_see_their_running_timer_without_the_title_of_a_task_hidden_from_them(): void
    {
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $hiddenTask = Task::factory()->for(TaskList::factory()->for($project))->hiddenFromSubcontractors()->create(['title' => 'HIDDEN-TASK']);
        Timer::factory()->for($subcontractor)->for($hiddenTask)->create();

        Livewire::actingAs($subcontractor)->test('pages::dashboard')
            ->assertSee('Timer running')
            ->assertDontSee('HIDDEN-TASK')
            ->assertDontSee(route('projects.tasks.show', [$project, $hiddenTask]));
    }

    public function test_subcontractors_see_which_visible_task_their_timer_runs_on_and_whose_timer_it_is(): void
    {
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $colleague = $this->userOfType(UserType::Subcontractor, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['title' => 'Slider build']);
        Timer::factory()->for($subcontractor)->for($task)->create();
        Timer::factory()->for($colleague)->for(Task::factory()->for(TaskList::factory()->for($project))->create(['title' => 'COLLEAGUE-TASK']))->create();

        Livewire::actingAs($subcontractor)->test('pages::dashboard')
            ->assertSee('Slider build')
            ->assertSee(route('projects.tasks.show', [$project, $task]))
            ->assertDontSee('COLLEAGUE-TASK');
        Livewire::actingAs($colleague)->test('pages::dashboard')
            ->assertSee('COLLEAGUE-TASK')
            ->assertDontSee('Slider build');
    }

    public function test_subcontractors_without_a_running_timer_see_that_none_runs(): void
    {
        $subcontractor = User::factory()->subcontractor()->create();

        Livewire::actingAs($subcontractor)->test('pages::dashboard')
            ->assertSee('No timer running.');
    }

    public function test_clients_see_no_time_information(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();
        TimeEntry::factory()->for($task)->for($subcontractor)->create(['minutes' => 827]);
        Timer::factory()->for($subcontractor)->for($task)->create();

        $response = $this->actingAs($client)->get(route('dashboard'));

        $response->assertOk()
            ->assertDontSee(['data-test="team-time"', 'data-test="own-time"', 'data-test="timer-status"', 'data-started-at'], false)
            ->assertDontSee(['Time this week', 'My time this week', 'Timer running', 'No timer running', '13:47']);
        $component = Livewire::actingAs($client)->test('pages::dashboard');
        $this->assertNull($component->instance()->teamTime);
        $this->assertNull($component->instance()->ownTime);
        $this->assertNull($component->instance()->timer);
    }
}
