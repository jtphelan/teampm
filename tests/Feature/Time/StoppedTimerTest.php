<?php

namespace Tests\Feature\Time;

use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class StoppedTimerTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_opens_with_the_time_logged_and_the_description_the_timer_recorded(): void
    {
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $task = Task::factory()->for($this->taskIn($project)->taskList)->create(['title' => 'Build the header']);
        $entry = TimeEntry::factory()->for($subcontractor)->for($task)->create(['minutes' => 45, 'description' => 'Wrote the markup']);

        Livewire::actingAs($subcontractor)->test('time.stopped-timer')
            ->dispatch('timer-stopped', entryId: $entry->id)
            ->assertSet('entryId', $entry->id)
            ->assertSet('description', 'Wrote the markup')
            ->assertSee('Logged 0:45 on “Build the header”.');
    }

    public function test_leaves_out_a_task_the_viewer_can_no_longer_see(): void
    {
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $task = Task::factory()->for($this->taskIn($project)->taskList)->hiddenFromSubcontractors()->create(['title' => 'HIDDEN-TASK']);
        $entry = TimeEntry::factory()->for($subcontractor)->for($task)->create(['minutes' => 45]);

        Livewire::actingAs($subcontractor)->test('time.stopped-timer')
            ->dispatch('timer-stopped', entryId: $entry->id)
            ->assertSee('Logged 0:45.')
            ->assertDontSee('HIDDEN-TASK');
    }

    public function test_saving_adds_to_the_description_and_keeps_the_rest_of_the_entry(): void
    {
        $subcontractor = User::factory()->subcontractor()->create();
        $entry = TimeEntry::factory()->for($subcontractor)->nonBillable()->create([
            'spent_on' => '2026-11-26',
            'minutes' => 45,
            'description' => 'Wrote the markup',
        ]);

        Livewire::actingAs($subcontractor)->test('time.stopped-timer')
            ->dispatch('timer-stopped', entryId: $entry->id)
            ->set('description', 'Wrote the markup and styled the menu')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('time-logged', taskId: $entry->task_id);

        $entry->refresh();
        $this->assertSame('Wrote the markup and styled the menu', $entry->description);
        $this->assertSame(45, $entry->minutes);
        $this->assertSame('2026-11-26', $entry->spent_on->toDateString());
        $this->assertFalse($entry->billable);
    }

    public function test_the_description_may_be_left_empty(): void
    {
        $admin = User::factory()->admin()->create();
        $entry = TimeEntry::factory()->for($admin)->create(['description' => 'Wrote the markup']);

        Livewire::actingAs($admin)->test('time.stopped-timer')
            ->dispatch('timer-stopped', entryId: $entry->id)
            ->set('description', '')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertNull($entry->refresh()->description);
    }

    public function test_refuses_a_description_over_two_thousand_characters(): void
    {
        $subcontractor = User::factory()->subcontractor()->create();
        $entry = TimeEntry::factory()->for($subcontractor)->create(['description' => 'Wrote the markup']);

        Livewire::actingAs($subcontractor)->test('time.stopped-timer')
            ->dispatch('timer-stopped', entryId: $entry->id)
            ->set('description', str_repeat('a', 2001))
            ->call('save')
            ->assertHasErrors('description');

        $this->assertSame('Wrote the markup', $entry->refresh()->description);
    }

    public function test_never_opens_or_saves_an_entry_that_is_not_the_viewers_own(): void
    {
        $admin = User::factory()->admin()->create();
        $othersEntry = TimeEntry::factory()->create(['description' => 'SOMEONE-ELSES-WORK']);

        Livewire::actingAs($admin)->test('time.stopped-timer')
            ->dispatch('timer-stopped', entryId: $othersEntry->id)
            ->assertSet('entryId', null)
            ->assertSet('description', '')
            ->assertDontSee('SOMEONE-ELSES-WORK')
            ->call('save')
            ->assertNotFound();

        $this->assertSame('SOMEONE-ELSES-WORK', $othersEntry->refresh()->description);
    }
}
