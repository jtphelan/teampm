<?php

namespace Tests\Feature\Time;

use App\Actions\Time\LogTime;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\TimeEntry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class LogTimeTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_logs_time_on_a_task_with_its_project(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $task = $this->taskIn($project);

        $entry = app(LogTime::class)->handle($subcontractor, $task, '2026-11-24', 90, '  Wireframes ', false);

        $entry->refresh();
        $this->assertSame($subcontractor->id, $entry->user_id);
        $this->assertSame($task->id, $entry->task_id);
        $this->assertSame($project->id, $entry->project_id);
        $this->assertSame('2026-11-24', $entry->spent_on->toDateString());
        $this->assertSame(90, $entry->minutes);
        $this->assertSame('Wireframes', $entry->description);
        $this->assertFalse($entry->billable);
        $this->assertNull($entry->started_at);
        $this->assertNull($entry->ended_at);
    }

    public function test_accepts_a_date_object_and_an_empty_description(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $admin = $this->userOfType(UserType::Admin);

        $entry = app(LogTime::class)->handle($admin, Task::factory()->create(), CarbonImmutable::parse('2026-11-26'), 1440, '   ', true);

        $this->assertSame('2026-11-26', $entry->refresh()->spent_on->toDateString());
        $this->assertNull($entry->description);
    }

    public function test_today_follows_the_users_timezone(): void
    {
        $this->travelTo('2026-11-27 03:00:00');
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $subcontractor->forceFill(['timezone' => 'America/Chicago'])->save();
        $task = $this->taskIn($project);

        $entry = app(LogTime::class)->handle($subcontractor, $task, '2026-11-26', 30, null, true);

        $this->assertSame('2026-11-26', $entry->refresh()->spent_on->toDateString());
        $this->assertValidationError('spent_on', 'Time can’t be logged on a future date.', fn () => app(LogTime::class)->handle($subcontractor, $task, '2026-11-27', 30, null, true));
        $this->assertSame(1, TimeEntry::query()->count());
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function invalidMinutes(): array
    {
        return [
            'zero' => [0, 'Log at least one minute.'],
            'negative' => [-5, 'Log at least one minute.'],
            'more than a day' => [1441, 'An entry can be at most 24 hours.'],
        ];
    }

    #[DataProvider('invalidMinutes')]
    public function test_rejects_minutes_outside_one_minute_to_one_day(int $minutes, string $message): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $admin = $this->userOfType(UserType::Admin);
        $task = Task::factory()->create();

        $this->assertValidationError('minutes', $message, fn () => app(LogTime::class)->handle($admin, $task, '2026-11-26', $minutes, null, true));
        $this->assertSame(0, TimeEntry::query()->count());
    }

    public function test_rejects_a_malformed_date(): void
    {
        $admin = $this->userOfType(UserType::Admin);

        $this->expectException(ValidationException::class);

        app(LogTime::class)->handle($admin, Task::factory()->create(), '26/11/2026', 30, null, true);
    }

    public function test_time_does_not_exist_for_clients(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);

        $this->assertDeniedAsNotFound(fn () => app(LogTime::class)->handle($client, $this->taskIn($project), now(), 30, null, true));
        $this->assertSame(0, TimeEntry::query()->count());
    }

    public function test_hides_tasks_the_subcontractor_cannot_see(): void
    {
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $hiddenTask = Task::factory()->for(TaskList::factory()->for($project)->hiddenFromSubcontractors())->create();
        $otherProjectTask = Task::factory()->create();

        $this->assertDeniedAsNotFound(fn () => app(LogTime::class)->handle($subcontractor, $hiddenTask, now(), 30, null, true));
        $this->assertDeniedAsNotFound(fn () => app(LogTime::class)->handle($subcontractor, $otherProjectTask, now(), 30, null, true));
        $this->assertSame(0, TimeEntry::query()->count());
    }

    private function assertValidationError(string $key, string $message, \Closure $callback): void
    {
        try {
            $callback();
        } catch (ValidationException $exception) {
            $this->assertSame([$message], $exception->errors()[$key] ?? null);

            return;
        }

        $this->fail("Expected a validation error on [{$key}].");
    }
}
