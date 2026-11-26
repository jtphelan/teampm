<?php

namespace Tests\Feature\Time;

use App\Actions\Time\StartTimer;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\TimeEntry;
use App\Models\Timer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class StartTimerTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_starts_a_timer_on_a_task_the_subcontractor_can_see(): void
    {
        $this->travelTo('2026-11-26 10:00:00');
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $task = $this->taskIn($project);

        $timer = app(StartTimer::class)->handle($subcontractor, $task, '  Fixing the header  ', false);

        $this->assertModelExists($timer);
        $this->assertSame($subcontractor->id, $timer->user_id);
        $this->assertSame($task->id, $timer->task_id);
        $this->assertSame('2026-11-26 10:00:00', $timer->refresh()->started_at->toDateTimeString());
        $this->assertSame('Fixing the header', $timer->description);
        $this->assertFalse($timer->billable);
    }

    public function test_starting_a_second_timer_stops_the_first_and_records_its_time(): void
    {
        $this->travelTo('2026-11-26 10:00:00');
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $first = $this->taskIn($project);
        $second = $this->taskIn($project);
        app(StartTimer::class)->handle($subcontractor, $first, 'First');
        $this->travelTo('2026-11-26 10:45:00');

        $timer = app(StartTimer::class)->handle($subcontractor, $second);

        $this->assertSame(1, Timer::query()->count());
        $this->assertSame($second->id, $timer->task_id);
        $this->assertSame('2026-11-26 10:45:00', $timer->refresh()->started_at->toDateTimeString());
        $entry = TimeEntry::query()->sole();
        $this->assertSame($first->id, $entry->task_id);
        $this->assertSame(45, $entry->minutes);
        $this->assertSame('First', $entry->description);
    }

    public function test_starting_the_task_that_is_already_running_keeps_the_timer(): void
    {
        $this->travelTo('2026-11-26 10:00:00');
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $task = $this->taskIn($project);
        $running = app(StartTimer::class)->handle($subcontractor, $task);
        $this->travelTo('2026-11-26 10:20:00');

        $timer = app(StartTimer::class)->handle($subcontractor, $task);

        $this->assertTrue($timer->is($running));
        $this->assertSame('2026-11-26 10:00:00', $timer->refresh()->started_at->toDateTimeString());
        $this->assertSame(0, TimeEntry::query()->count());
    }

    public function test_admins_may_start_a_timer_on_any_task(): void
    {
        $admin = $this->userOfType(UserType::Admin);
        $task = Task::factory()->hiddenFromSubcontractors()->hiddenFromClients()->create();

        $timer = app(StartTimer::class)->handle($admin, $task);

        $this->assertModelExists($timer);
    }

    public function test_time_does_not_exist_for_clients(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $task = $this->taskIn($project);

        $this->assertDeniedAsNotFound(fn () => app(StartTimer::class)->handle($client, $task));
        $this->assertSame(0, Timer::query()->count());
    }

    public function test_hides_tasks_the_subcontractor_cannot_see(): void
    {
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $hiddenTask = Task::factory()->for(TaskList::factory()->for($project))->hiddenFromSubcontractors()->create();
        $otherProjectTask = Task::factory()->create();

        $this->assertDeniedAsNotFound(fn () => app(StartTimer::class)->handle($subcontractor, $hiddenTask));
        $this->assertDeniedAsNotFound(fn () => app(StartTimer::class)->handle($subcontractor, $otherProjectTask));
        $this->assertSame(0, Timer::query()->count());
    }

    public function test_rejects_a_description_longer_than_255_characters_and_keeps_the_running_timer(): void
    {
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $running = Timer::factory()->for($subcontractor)->for($this->taskIn($project))->create();

        try {
            app(StartTimer::class)->handle($subcontractor, $this->taskIn($project), str_repeat('a', 256));
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('description', $exception->errors());
        }

        $this->assertModelExists($running);
        $this->assertSame(0, TimeEntry::query()->count());
    }
}
