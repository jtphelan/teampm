<?php

namespace Tests\Feature\Time;

use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\Timer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class TimerIndicatorTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_shows_only_the_signed_in_users_running_timer(): void
    {
        $this->travelTo('2026-11-26 10:30:00');
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $colleague = $this->userOfType(UserType::Subcontractor, $project);
        $task = Task::factory()->for($this->taskIn($project)->taskList)->create(['title' => 'COLLEAGUES-TASK']);
        Timer::factory()->for($colleague)->for($task)->create(['started_at' => '2026-11-26 09:00:00']);

        $this->actingAs($subcontractor)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-test="timer-indicator"', false)
            ->assertDontSee('data-running', false)
            ->assertDontSee('COLLEAGUES-TASK')
            ->assertDontSee('1:30:00');
    }

    public function test_shows_the_running_timer_with_a_task_link_and_elapsed_time(): void
    {
        $this->travelTo('2026-11-26 10:30:00');
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $task = Task::factory()->for($this->taskIn($project)->taskList)->create(['title' => 'Build the header']);
        Timer::factory()->for($subcontractor)->for($task)->create(['started_at' => '2026-11-26 09:00:00']);

        Livewire::actingAs($subcontractor)->test('time.indicator')
            ->assertSee('data-running', false)
            ->assertSee('Build the header')
            ->assertSee('href="'.route('projects.tasks.show', [$project, $task]).'"', false)
            ->assertSee('data-task-link="'.$task->id.'"', false)
            ->assertSee('1:30:00')
            ->assertSee(__('Timers stop automatically after 12 hours.'));
    }

    public function test_hides_the_task_once_the_user_can_no_longer_see_it(): void
    {
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $task = Task::factory()->for($this->taskIn($project)->taskList)->hiddenFromSubcontractors()->create(['title' => 'HIDDEN-TASK']);
        Timer::factory()->for($subcontractor)->for($task)->create();

        Livewire::actingAs($subcontractor)->test('time.indicator')
            ->assertSee('Timer running')
            ->assertDontSee('HIDDEN-TASK')
            ->assertDontSee('data-task-link', false);
    }

    public function test_stopping_records_the_users_timer_and_announces_it(): void
    {
        $this->travelTo('2026-11-26 10:30:00');
        $subcontractor = User::factory()->subcontractor()->create();
        $task = Task::factory()->create();
        Timer::factory()->for($subcontractor)->for($task)->create(['started_at' => '2026-11-26 10:00:00']);
        $othersTimer = Timer::factory()->create();

        $component = Livewire::actingAs($subcontractor)->test('time.indicator')
            ->assertSeeLivewire('time.stopped-timer')
            ->call('stop')
            ->assertDispatched('timer-changed')
            ->assertDispatched('time-logged', taskId: $task->id)
            ->assertDontSee('data-running', false);

        $entry = TimeEntry::query()->whereBelongsTo($subcontractor)->sole();
        $component->assertDispatched('timer-stopped', entryId: $entry->id);
        $this->assertSame(30, $entry->minutes);
        $this->assertModelExists($othersTimer);
    }

    public function test_picks_up_a_timer_started_elsewhere_when_told_it_changed(): void
    {
        $subcontractor = User::factory()->subcontractor()->create();
        $component = Livewire::actingAs($subcontractor)->test('time.indicator')->assertDontSee('data-running', false);

        Timer::factory()->for($subcontractor)->create();

        $component->dispatch('timer-changed')->assertSee('data-running', false);
    }

    public function test_resyncing_after_the_timer_changed_in_another_tab_tells_the_other_time_components(): void
    {
        $subcontractor = User::factory()->subcontractor()->create();
        $stoppedElsewhere = Timer::factory()->for($subcontractor)->create();
        $component = Livewire::actingAs($subcontractor)->test('time.indicator')->assertSee('data-running', false);
        $stoppedElsewhere->delete();

        $component->call('resync', $stoppedElsewhere->id)
            ->assertDispatched('timer-changed')
            ->assertDontSee('data-running', false);
    }

    public function test_resyncing_an_unchanged_timer_tells_no_one(): void
    {
        $subcontractor = User::factory()->subcontractor()->create();
        $timer = Timer::factory()->for($subcontractor)->create();

        Livewire::actingAs($subcontractor)->test('time.indicator')
            ->call('resync', $timer->id)
            ->assertNotDispatched('timer-changed')
            ->assertSee('data-running', false);
    }

    public function test_renders_nothing_for_clients(): void
    {
        $client = $this->userOfType(UserType::Client);

        Livewire::actingAs($client)->test('time.indicator')
            ->assertDontSee('data-test="timer-indicator"', false)
            ->assertDontSee('visibilitychange');
    }
}
