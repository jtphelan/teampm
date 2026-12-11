<?php

namespace Tests\Feature\Mcp\Tools;

use App\Enums\ActivityType;
use App\Mcp\Tools\LogTimeTool;
use App\Models\Task;
use App\Models\TimeEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\TestCase;

class LogTimeToolTest extends TestCase
{
    use InteractsWithMcp, RefreshDatabase;

    public function test_logs_billable_time_on_today_in_the_admins_timezone(): void
    {
        $this->travelTo('2026-12-11 03:00:00');
        $admin = $this->admin();
        $admin->forceFill(['timezone' => 'America/Chicago'])->save();
        $task = Task::factory()->create();

        $response = $this->callTool($admin, LogTimeTool::class, ['task_id' => $task->id, 'minutes' => 30, 'description' => 'Call with the client']);

        $entry = TimeEntry::query()->sole();
        $response->assertOk();
        $response->assertStructuredContentPaths(['entry.id' => $entry->id, 'entry.spent_on' => '2026-12-10', 'entry.minutes' => 30]);
        $this->assertSame('2026-12-10', $entry->spent_on->toDateString());
        $this->assertSame(30, $entry->minutes);
        $this->assertSame('Call with the client', $entry->description);
        $this->assertTrue($entry->billable);
        $this->assertTrue($entry->user->is($admin));
        $this->assertDatabaseHas('activities', ['time_entry_id' => $entry->id, 'type' => ActivityType::TimeLogged->value]);
    }

    public function test_rejects_more_than_a_day(): void
    {
        $response = $this->callTool($this->admin(), LogTimeTool::class, ['task_id' => Task::factory()->create()->id, 'minutes' => 1441]);

        $response->assertHasErrors(['An entry can be at most 24 hours.']);
        $this->assertDatabaseCount('time_entries', 0);
    }
}
