<?php

namespace Tests\Feature\Time;

use App\Models\TimeEntry;
use App\Models\Timer;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StopStaleTimersCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_stops_timers_running_longer_than_twelve_hours_and_records_twelve_hours_each(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $forgotten = Timer::factory()->for(User::factory()->subcontractor())->create(['started_at' => '2026-11-24 08:00:00']);
        $justOver = Timer::factory()->for(User::factory()->admin())->create(['started_at' => '2026-11-25 23:59:59']);
        $twelveHours = Timer::factory()->for(User::factory()->subcontractor())->create(['started_at' => '2026-11-26 00:00:00']);
        $recent = Timer::factory()->for(User::factory()->subcontractor())->create(['started_at' => '2026-11-26 11:00:00']);

        $this->artisan('time:stop-stale-timers')
            ->expectsOutputToContain('Stopped 2 stale timers.')
            ->assertSuccessful();

        $this->assertModelMissing($forgotten);
        $this->assertModelMissing($justOver);
        $this->assertModelExists($twelveHours);
        $this->assertModelExists($recent);
        $entries = TimeEntry::query()->orderBy('user_id')->get();
        $this->assertSame([$forgotten->user_id, $justOver->user_id], $entries->pluck('user_id')->all());
        $this->assertSame([720, 720], $entries->pluck('minutes')->all());
    }

    public function test_is_scheduled_hourly(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, 'time:stop-stale-timers'));

        $this->assertNotNull($event);
        $this->assertSame('0 * * * *', $event->expression);
    }
}
