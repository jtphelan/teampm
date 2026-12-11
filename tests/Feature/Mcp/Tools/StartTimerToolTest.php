<?php

namespace Tests\Feature\Mcp\Tools;

use App\Mcp\Tools\StartTimerTool;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\Timer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\TestCase;

class StartTimerToolTest extends TestCase
{
    use InteractsWithMcp, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();
    }

    public function test_starts_a_timer_on_the_task(): void
    {
        $admin = $this->admin();
        $task = Task::factory()->create();

        $response = $this->callTool($admin, StartTimerTool::class, ['task_id' => $task->id, 'description' => 'Design review', 'billable' => false]);

        $response->assertOk();
        $response->assertStructuredContentPaths([
            'timer.task.id' => $task->id,
            'timer.description' => 'Design review',
            'timer.billable' => false,
            'stopped_previous_timer' => false,
        ]);
        $timer = Timer::query()->sole();
        $this->assertTrue($timer->user->is($admin));
        $this->assertSame($task->id, $timer->task_id);
        $this->assertSame('Design review', $timer->description);
        $this->assertFalse($timer->billable);
    }

    public function test_refuses_to_replace_a_timer_running_on_another_task(): void
    {
        $admin = $this->admin();
        $running = $this->runningTimer($admin, Task::factory()->create(['title' => 'Old task']));

        $response = $this->callTool($admin, StartTimerTool::class, ['task_id' => Task::factory()->create()->id]);

        $response->assertHasErrors(['Your timer is already running on #'.$running->task_id.' “Old task”. Pass stop_running true to stop and record it, then start this one.']);
        $this->assertSame($running->task_id, Timer::query()->sole()->task_id);
        $this->assertDatabaseCount('time_entries', 0);
    }

    public function test_records_the_running_timer_and_starts_the_new_one_with_stop_running(): void
    {
        $admin = $this->admin();
        $previous = Task::factory()->create();
        $next = Task::factory()->create();
        $this->runningTimer($admin, $previous);

        $response = $this->callTool($admin, StartTimerTool::class, ['task_id' => $next->id, 'stop_running' => true]);

        $response->assertOk();
        $response->assertStructuredContentPaths(['timer.task.id' => $next->id, 'stopped_previous_timer' => true]);
        $this->assertSame($next->id, Timer::query()->sole()->task_id);
        $entry = TimeEntry::query()->sole();
        $this->assertSame($previous->id, $entry->task_id);
        $this->assertSame(30, $entry->minutes);
        $this->assertTrue($entry->user->is($admin));
    }

    private function runningTimer(User $user, Task $task): Timer
    {
        return Timer::factory()->create(['user_id' => $user->id, 'task_id' => $task->id, 'started_at' => now()->subMinutes(30)]);
    }
}
