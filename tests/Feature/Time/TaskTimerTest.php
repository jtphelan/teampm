<?php

namespace Tests\Feature\Time;

use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\TimeEntry;
use App\Models\Timer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class TaskTimerTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_clients_receive_no_time_at_all(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        TimeEntry::factory()->for($task)->create(['minutes' => 437, 'description' => 'SUB-TIME-CANARY']);
        TimeEntry::factory()->for($task)->for(User::factory()->admin())->create(['minutes' => 251, 'description' => 'ADMIN-TIME-CANARY']);

        $page = $this->actingAs($client)->get(route('projects.tasks.show', [$project, $task]));
        $timer = Livewire::actingAs($client)->test('time.task-timer', ['task' => $task]);

        $page->assertOk()->assertSee($task->title)->assertDontSee('data-test="task-timer"', false);
        foreach (['SUB-TIME-CANARY', 'ADMIN-TIME-CANARY', '7:17', '4:11', '11:28', 'Log time'] as $secret) {
            $page->assertDontSee($secret);
            $timer->assertDontSee($secret);
        }
        $this->assertStringNotContainsString('CANARY', (string) json_encode($timer->snapshot));
    }

    public function test_clients_cannot_start_or_log_time_through_the_component(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);

        Livewire::actingAs($client)->test('time.task-timer', ['task' => $task])->call('start')->assertNotFound();
        Livewire::actingAs($client)->test('time.task-timer', ['task' => $task])->call('openLog')->assertNotFound();

        $this->assertSame(0, Timer::query()->count());
    }

    public function test_subcontractors_see_only_their_own_entries_and_total(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        TimeEntry::factory()->for($task)->for($subcontractor)->create(['minutes' => 95, 'description' => 'MY-ENTRY']);
        $colleagues = TimeEntry::factory()->for($task)->create(['minutes' => 437, 'description' => 'COLLEAGUE-ENTRY']);

        Livewire::actingAs($subcontractor)->test('time.task-timer', ['task' => $task])
            ->assertSee('MY-ENTRY')
            ->assertSee('1:35')
            ->assertDontSee('COLLEAGUE-ENTRY')
            ->assertDontSee('7:17')
            ->assertDontSee('Task total')
            ->assertDontSee('data-test="task-time-total"', false)
            ->call('editEntry', $colleagues->id)
            ->assertNotFound();
    }

    public function test_admins_see_every_entry_with_names_and_the_task_total(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $admin = $this->userOfType(UserType::Admin);
        $subcontractor = User::factory()->subcontractor()->create(['name' => 'Sam Subby']);
        TimeEntry::factory()->for($task)->for($subcontractor)->create(['minutes' => 95]);
        TimeEntry::factory()->for($task)->for($admin)->create(['minutes' => 30]);

        Livewire::actingAs($admin)->test('time.task-timer', ['task' => $task])
            ->assertSee('Sam Subby')
            ->assertSeeInOrder(['Your time', '0:30', 'Task total', '2:05']);
    }

    public function test_admins_see_how_far_the_task_total_runs_over_the_estimate(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['estimated_minutes' => 60]);
        $admin = $this->userOfType(UserType::Admin);
        TimeEntry::factory()->for($task)->for(User::factory()->subcontractor())->create(['minutes' => 95]);
        TimeEntry::factory()->for($task)->for($admin)->create(['minutes' => 30]);

        Livewire::actingAs($admin)->test('time.task-timer', ['task' => $task])
            ->assertSeeInOrder(['Task total', '2:05', 'Overage', '1:05']);
    }

    public function test_a_subcontractors_overage_counts_only_their_own_time(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['estimated_minutes' => 60]);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        TimeEntry::factory()->for($task)->for($subcontractor)->create(['minutes' => 75]);
        TimeEntry::factory()->for($task)->create(['minutes' => 437]);

        Livewire::actingAs($subcontractor)->test('time.task-timer', ['task' => $task])
            ->assertSeeInOrder(['Your time', '1:15', 'Overage', '0:15'])
            ->assertDontSee('7:32');
    }

    /**
     * @return array<string, array{int|null}>
     */
    public static function estimatesNotExceeded(): array
    {
        return [
            'no estimate' => [null],
            'total equal to the estimate' => [125],
        ];
    }

    #[DataProvider('estimatesNotExceeded')]
    public function test_shows_no_overage_until_the_total_passes_an_estimate(?int $estimate): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->create(['estimated_minutes' => $estimate]);
        $admin = $this->userOfType(UserType::Admin);
        TimeEntry::factory()->for($task)->for($admin)->create(['minutes' => 125]);

        Livewire::actingAs($admin)->test('time.task-timer', ['task' => $task])
            ->assertSee('2:05')
            ->assertDontSeeHtml('data-test="task-time-overage"');
    }

    public function test_starting_creates_the_timer_and_announces_it(): void
    {
        $this->travelTo('2026-11-26 10:00:00');
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);

        Livewire::actingAs($subcontractor)->test('time.task-timer', ['task' => $task])
            ->set('timerDescription', 'Header')
            ->call('start')
            ->assertDispatched('timer-changed')
            ->assertSee('data-test="task-timer-running"', false)
            ->assertSee('0:00:00');

        $timer = Timer::query()->sole();
        $this->assertSame($task->id, $timer->task_id);
        $this->assertSame('Header', $timer->description);
    }

    public function test_starting_while_another_task_runs_asks_first_then_switches(): void
    {
        $this->travelTo('2026-11-26 10:00:00');
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $other = $this->taskIn($project);
        $task = $this->taskIn($project);
        Timer::factory()->for($subcontractor)->for($other)->create(['started_at' => '2026-11-26 09:00:00']);

        $component = Livewire::actingAs($subcontractor)->test('time.task-timer', ['task' => $task])
            ->call('start')
            ->assertNotDispatched('timer-changed')
            ->assertSee('Stop timer on “'.$other->title.'” and start here?');

        $this->assertSame($other->id, Timer::query()->sole()->task_id);

        $component->call('start', true)->assertDispatched('timer-changed');

        $this->assertSame($task->id, Timer::query()->sole()->task_id);
        $this->assertSame(60, TimeEntry::query()->where('task_id', $other->id)->sole()->minutes);
    }

    public function test_stopping_records_the_entry_and_announces_it(): void
    {
        $this->travelTo('2026-11-26 10:30:00');
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        Timer::factory()->for($subcontractor)->for($task)->create(['started_at' => '2026-11-26 10:00:00']);

        $component = Livewire::actingAs($subcontractor)->test('time.task-timer', ['task' => $task])
            ->assertSee('0:30:00')
            ->call('stop')
            ->assertDispatched('timer-changed')
            ->assertDispatched('time-logged', taskId: $task->id)
            ->assertDontSee('data-test="task-timer-running"', false)
            ->assertSee('0:30');

        $entry = TimeEntry::query()->sole();
        $component->assertDispatched('timer-stopped', entryId: $entry->id);
        $this->assertSame(30, $entry->minutes);
        $this->assertSame(0, Timer::query()->count());
    }

    public function test_shows_an_entry_changed_elsewhere_once_told_time_was_logged_on_the_task(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $entry = TimeEntry::factory()->for($subcontractor)->for($task)->create(['description' => 'Header layout']);

        $component = Livewire::actingAs($subcontractor)->test('time.task-timer', ['task' => $task])
            ->assertSee('Header layout');

        $entry->update(['description' => 'Header layout and mobile menu']);

        $component->dispatch('time-logged', taskId: $task->id)
            ->assertSee('Header layout and mobile menu');
    }

    public function test_logging_time_creates_an_entry_from_hours_and_minutes(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);

        Livewire::actingAs($subcontractor)->test('time.task-timer', ['task' => $task])
            ->call('openLog')
            ->assertSet('logDate', '2026-11-26')
            ->assertSet('logBillable', true)
            ->set('logHours', '1')
            ->set('logMinutes', '15')
            ->set('logDescription', 'Review')
            ->call('saveEntry')
            ->assertHasNoErrors()
            ->assertDispatched('time-logged', taskId: $task->id);

        $entry = TimeEntry::query()->sole();
        $this->assertSame(75, $entry->minutes);
        $this->assertSame('2026-11-26', $entry->spent_on->toDateString());
        $this->assertSame('Review', $entry->description);
        $this->assertTrue($entry->billable);
    }

    public function test_logging_shows_the_actions_validation_errors_on_the_form(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);

        Livewire::actingAs($subcontractor)->test('time.task-timer', ['task' => $task])
            ->call('openLog')
            ->set('logDate', '2026-11-27')
            ->set('logHours', '')
            ->set('logMinutes', '0')
            ->call('saveEntry')
            ->assertHasErrors(['logDate', 'logDuration'])
            ->assertNotDispatched('time-logged');

        $this->assertSame(0, TimeEntry::query()->count());
    }

    public function test_editing_and_deleting_the_viewers_own_entry(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $entry = TimeEntry::factory()->for($task)->for($subcontractor)->create(['spent_on' => '2026-11-25', 'minutes' => 30]);

        $component = Livewire::actingAs($subcontractor)->test('time.task-timer', ['task' => $task])
            ->call('editEntry', $entry->id)
            ->assertSet('logHours', '0')
            ->assertSet('logMinutes', '30')
            ->set('logHours', '2')
            ->call('saveEntry')
            ->assertHasNoErrors();

        $this->assertSame(150, $entry->refresh()->minutes);

        $component->call('confirmDelete', $entry->id)->call('deleteEntry')->assertDispatched('time-logged', taskId: $task->id);

        $this->assertModelMissing($entry);
    }

    public function test_renders_nothing_once_the_task_is_hidden_from_the_subcontractor(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        TimeEntry::factory()->for($task)->for($subcontractor)->create(['description' => 'MY-ENTRY']);
        $component = Livewire::actingAs($subcontractor)->test('time.task-timer', ['task' => $task]);

        Task::query()->whereKey($task->id)->update(['hidden_from_subcontractors' => true]);

        $component->call('refreshTimer')->assertDontSee('MY-ENTRY')->assertDontSee('data-test="task-timer"', false);
        $component->call('start')->assertNotFound();
    }
}
