<?php

namespace Tests\Feature\Mcp\Tools;

use App\Mcp\Tools\StopTimerTool;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\Timer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\TestCase;

class StopTimerToolTest extends TestCase
{
    use InteractsWithMcp, RefreshDatabase;

    public function test_records_the_running_timer_with_the_description(): void
    {
        $this->freezeTime();
        $admin = $this->admin();
        $task = Task::factory()->create();
        Timer::factory()->create(['user_id' => $admin->id, 'task_id' => $task->id, 'started_at' => now()->subMinutes(45)]);

        $response = $this->callTool($admin, StopTimerTool::class, ['description' => 'Fixed the header']);

        $entry = TimeEntry::query()->sole();
        $response->assertOk();
        $response->assertStructuredContentPaths([
            'stopped' => true,
            'entry.id' => $entry->id,
            'entry.task.id' => $task->id,
            'entry.minutes' => 45,
            'entry.description' => 'Fixed the header',
        ]);
        $this->assertSame(45, $entry->minutes);
        $this->assertSame('Fixed the header', $entry->description);
        $this->assertTrue($entry->user->is($admin));
        $this->assertDatabaseCount('timers', 0);
    }

    public function test_reports_that_no_timer_is_running(): void
    {
        $response = $this->callTool($this->admin(), StopTimerTool::class);

        $response->assertOk();
        $response->assertStructuredContentPaths(['stopped' => false, 'message' => 'No timer is running.']);
        $this->assertDatabaseCount('time_entries', 0);
    }
}
