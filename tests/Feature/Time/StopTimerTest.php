<?php

namespace Tests\Feature\Time;

use App\Actions\Time\StopTimer;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\Timer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class StopTimerTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_records_the_timer_as_an_entry_and_deletes_the_timer(): void
    {
        $this->travelTo('2026-11-26 15:45:00');
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $task = $this->taskIn($project);
        $timer = Timer::factory()->for($subcontractor)->for($task)->create([
            'started_at' => '2026-11-26 14:30:00',
            'description' => 'Header layout',
            'billable' => false,
        ]);

        $entry = app(StopTimer::class)->handle($subcontractor);

        $this->assertModelMissing($timer);
        $this->assertNotNull($entry);
        $entry->refresh();
        $this->assertSame($subcontractor->id, $entry->user_id);
        $this->assertSame($task->id, $entry->task_id);
        $this->assertSame($project->id, $entry->project_id);
        $this->assertSame(75, $entry->minutes);
        $this->assertSame('2026-11-26', $entry->spent_on->toDateString());
        $this->assertSame('2026-11-26 14:30:00', $entry->started_at?->toDateTimeString());
        $this->assertSame('2026-11-26 15:45:00', $entry->ended_at?->toDateTimeString());
        $this->assertSame('Header layout', $entry->description);
        $this->assertFalse($entry->billable);
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function elapsedTimes(): array
    {
        return [
            'a few seconds count as one minute' => [10, 1],
            'zero seconds count as one minute' => [0, 1],
            'whole minutes stay as they are' => [45 * 60, 45],
            'a started minute rounds up' => [30 * 60 + 1, 31],
            'twelve hours stay as they are' => [12 * 3600, 720],
            'more than twelve hours count as twelve hours' => [12 * 3600 + 1, 720],
        ];
    }

    #[DataProvider('elapsedTimes')]
    public function test_rounds_the_elapsed_time_up_to_whole_minutes(int $elapsedSeconds, int $expectedMinutes): void
    {
        $this->travelTo('2026-11-26 10:00:00');
        $subcontractor = User::factory()->subcontractor()->create();
        Timer::factory()->for($subcontractor)->create(['started_at' => now()]);
        $this->travel($elapsedSeconds)->seconds();

        $entry = app(StopTimer::class)->handle($subcontractor);

        $this->assertSame($expectedMinutes, $entry?->minutes);
    }

    public function test_dates_the_entry_on_the_day_the_timer_started_in_the_users_timezone(): void
    {
        $this->travelTo('2026-11-27 06:15:00');
        $subcontractor = User::factory()->subcontractor()->create(['timezone' => 'America/Chicago']);
        Timer::factory()->for($subcontractor)->create(['started_at' => '2026-11-27 05:30:00']);

        $entry = app(StopTimer::class)->handle($subcontractor);

        $this->assertSame('2026-11-26', $entry?->refresh()->spent_on->toDateString());
        $this->assertSame(45, $entry->minutes);
    }

    public function test_records_the_time_after_the_user_lost_access_to_the_task(): void
    {
        $this->travelTo('2026-11-26 10:30:00');
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $task = $this->taskIn($project);
        Timer::factory()->for($subcontractor)->for($task)->create(['started_at' => '2026-11-26 10:00:00']);
        $task->forceFill(['hidden_from_subcontractors' => true])->save();
        $project->members()->detach($subcontractor);

        $entry = app(StopTimer::class)->handle($subcontractor);

        $this->assertSame($task->id, $entry?->task_id);
        $this->assertSame(30, $entry->minutes);
        $this->assertSame(0, Timer::query()->count());
    }

    public function test_records_the_time_on_a_task_that_was_deleted_meanwhile(): void
    {
        $this->travelTo('2026-11-26 10:30:00');
        $subcontractor = User::factory()->subcontractor()->create();
        $task = Task::factory()->create();
        Timer::factory()->for($subcontractor)->for($task)->create(['started_at' => '2026-11-26 10:00:00']);
        $task->delete();

        $entry = app(StopTimer::class)->handle($subcontractor);

        $this->assertSame($task->project_id, $entry?->project_id);
        $this->assertSame(30, $entry->minutes);
    }

    public function test_a_timer_left_running_for_days_records_twelve_hours_ending_twelve_hours_after_it_started(): void
    {
        $this->travelTo('2026-11-24 09:00:00');
        $subcontractor = User::factory()->subcontractor()->create();
        Timer::factory()->for($subcontractor)->create(['started_at' => now()]);
        $this->travelTo('2026-11-26 15:30:00');

        $entry = app(StopTimer::class)->handle($subcontractor);

        $this->assertNotNull($entry);
        $entry->refresh();
        $this->assertSame(720, $entry->minutes);
        $this->assertSame('2026-11-24', $entry->spent_on->toDateString());
        $this->assertSame('2026-11-24 09:00:00', $entry->started_at?->toDateTimeString());
        $this->assertSame('2026-11-24 21:00:00', $entry->ended_at?->toDateTimeString());
    }

    public function test_keeps_a_timer_that_started_at_or_after_the_given_moment_running(): void
    {
        $this->travelTo('2026-11-26 10:00:00');
        $subcontractor = User::factory()->subcontractor()->create();
        $timer = Timer::factory()->for($subcontractor)->create(['started_at' => '2026-11-26 09:00:00']);

        $entry = app(StopTimer::class)->handle($subcontractor, startedBefore: now()->subHour());

        $this->assertNull($entry);
        $this->assertModelExists($timer);
        $this->assertSame(0, TimeEntry::query()->count());
    }

    public function test_returns_null_and_changes_nothing_when_no_timer_is_running(): void
    {
        $subcontractor = User::factory()->subcontractor()->create();
        $othersTimer = Timer::factory()->create();

        $entry = app(StopTimer::class)->handle($subcontractor);

        $this->assertNull($entry);
        $this->assertModelExists($othersTimer);
        $this->assertSame(0, TimeEntry::query()->count());
    }
}
