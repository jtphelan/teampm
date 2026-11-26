<?php

namespace Tests\Feature\Actions\Tasks;

use App\Actions\Tasks\CreateTask;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Events\TaskCreated;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class CreateTaskTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_admin_creates_a_task_with_every_field_at_the_end_of_the_list(): void
    {
        $this->freezeTime();
        $list = TaskList::factory()->create();
        Task::factory()->for($list)->create(['position' => 4]);
        $admin = User::factory()->admin()->create();
        Event::fake([TaskCreated::class]);

        $task = app(CreateTask::class)->handle($admin, $list, [
            'title' => '  Launch  ',
            'client_description' => '<p>For the client</p>',
            'subcontractor_description' => '<p>For the subs</p>',
            'status' => 'completed',
            'priority' => TaskPriority::High->value,
            'due_on' => '2026-12-24',
            'estimated_minutes' => '90',
            'hidden_from_clients' => true,
            'hidden_from_subcontractors' => false,
        ]);

        $task->refresh();
        $this->assertSame('Launch', $task->title);
        $this->assertSame('<p>For the client</p>', $task->client_description);
        $this->assertSame('<p>For the subs</p>', $task->subcontractor_description);
        $this->assertSame(TaskStatus::Completed, $task->status);
        $this->assertSame(TaskPriority::High, $task->priority);
        $this->assertSame('2026-12-24', $task->due_on?->toDateString());
        $this->assertSame(90, $task->estimated_minutes);
        $this->assertTrue($task->hidden_from_clients);
        $this->assertFalse($task->hidden_from_subcontractors);
        $this->assertSame(5, $task->position);
        $this->assertSame($list->project_id, $task->project_id);
        $this->assertSame($admin->id, $task->creator_id);
        $this->assertSame(now()->toDateTimeString(), $task->completed_at?->toDateTimeString());

        Event::assertDispatched(TaskCreated::class, fn (TaskCreated $event): bool => $event->task->is($task) && $event->actor->is($admin));
    }

    public function test_first_task_in_an_empty_list_takes_position_zero(): void
    {
        $list = TaskList::factory()->create();

        $task = app(CreateTask::class)->handle(User::factory()->admin()->create(), $list, ['title' => 'First']);

        $this->assertSame(0, $task->refresh()->position);
    }

    public function test_client_task_ignores_injected_fields_and_starts_hidden_from_subcontractors(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $client = $this->userOfType(UserType::Client, $project);
        $otherUser = User::factory()->admin()->create();

        $task = app(CreateTask::class)->handle($client, $list, [
            'title' => 'Client request',
            'client_description' => '<p>Please fix</p>',
            'subcontractor_description' => '<p>Injected</p>',
            'status' => 'completed',
            'priority' => TaskPriority::High->value,
            'due_on' => '2026-12-24',
            'estimated_minutes' => 60,
            'hidden_from_clients' => true,
            'hidden_from_subcontractors' => false,
            'creator_id' => $otherUser->id,
            'project_id' => Project::factory()->create()->id,
            'position' => 99,
        ]);

        $task->refresh();
        $this->assertSame('<p>Please fix</p>', $task->client_description);
        $this->assertNull($task->subcontractor_description);
        $this->assertSame(TaskStatus::NotStarted, $task->status);
        $this->assertSame(TaskPriority::Medium, $task->priority);
        $this->assertNull($task->due_on);
        $this->assertNull($task->estimated_minutes);
        $this->assertFalse($task->hidden_from_clients);
        $this->assertTrue($task->hidden_from_subcontractors);
        $this->assertSame($client->id, $task->creator_id);
        $this->assertSame($project->id, $task->project_id);
        $this->assertSame(0, $task->position);
        $this->assertNull($task->completed_at);
    }

    public function test_subcontractor_task_ignores_injected_fields_and_starts_hidden_from_clients(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);

        $task = app(CreateTask::class)->handle($subcontractor, $list, [
            'title' => 'Found a bug',
            'subcontractor_description' => '<p>Details</p>',
            'client_description' => '<p>Injected</p>',
            'status' => 'in_progress',
            'hidden_from_clients' => false,
        ]);

        $task->refresh();
        $this->assertSame('<p>Details</p>', $task->subcontractor_description);
        $this->assertNull($task->client_description);
        $this->assertSame(TaskStatus::NotStarted, $task->status);
        $this->assertTrue($task->hidden_from_clients);
        $this->assertFalse($task->hidden_from_subcontractors);
    }

    public function test_sanitizes_descriptions(): void
    {
        $list = TaskList::factory()->create();

        $task = app(CreateTask::class)->handle(User::factory()->admin()->create(), $list, [
            'title' => 'Sanitized',
            'client_description' => '<p onclick="alert(1)">Hi<script>alert(1)</script></p>',
            'subcontractor_description' => '<p></p>',
        ]);

        $task->refresh();
        $this->assertSame('<p>Hi</p>', $task->client_description);
        $this->assertNull($task->subcontractor_description);
    }

    public function test_rejects_a_missing_title_and_creates_nothing(): void
    {
        $list = TaskList::factory()->create();
        Event::fake([TaskCreated::class]);

        try {
            app(CreateTask::class)->handle(User::factory()->admin()->create(), $list, ['title' => '   ']);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('title', $exception->errors());
        }

        $this->assertDatabaseCount('tasks', 0);
        Event::assertNotDispatched(TaskCreated::class);
    }

    /**
     * @return array<string, array{UserType}>
     */
    public static function nonAdminTypes(): array
    {
        return [
            'client' => [UserType::Client],
            'subcontractor' => [UserType::Subcontractor],
        ];
    }

    #[DataProvider('nonAdminTypes')]
    public function test_hides_lists_of_other_projects(UserType $type): void
    {
        $list = TaskList::factory()->create();

        $this->assertDeniedAsNotFound(fn () => app(CreateTask::class)->handle($this->userOfType($type), $list, ['title' => 'Nope']));
        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_hides_a_list_that_is_hidden_from_clients(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->hiddenFromClients()->create();
        $client = $this->userOfType(UserType::Client, $project);

        $this->assertDeniedAsNotFound(fn () => app(CreateTask::class)->handle($client, $list, ['title' => 'Nope']));
        $this->assertDatabaseCount('tasks', 0);
    }
}
