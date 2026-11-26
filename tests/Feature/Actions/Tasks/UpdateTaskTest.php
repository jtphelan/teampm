<?php

namespace Tests\Feature\Actions\Tasks;

use App\Actions\Tasks\UpdateTask;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Events\TaskUpdated;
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

class UpdateTaskTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_admin_update_returns_and_dispatches_only_the_fields_that_changed(): void
    {
        $task = Task::factory()->create(['title' => 'Old', 'priority' => TaskPriority::Low, 'estimated_minutes' => 30]);
        $admin = User::factory()->admin()->create();
        Event::fake([TaskUpdated::class]);

        $changes = app(UpdateTask::class)->handle($admin, $task, [
            'title' => 'New',
            'priority' => TaskPriority::High->value,
            'estimated_minutes' => 30,
        ]);

        $expected = [
            'title' => ['from' => 'Old', 'to' => 'New'],
            'priority' => ['from' => TaskPriority::Low, 'to' => TaskPriority::High],
        ];
        $this->assertSame($expected, $changes);
        $this->assertSame('New', $task->refresh()->title);
        $this->assertSame(TaskPriority::High, $task->priority);
        Event::assertDispatched(TaskUpdated::class, fn (TaskUpdated $event): bool => $event->task->is($task)
            && $event->actor->is($admin)
            && $event->changes === $expected);
    }

    public function test_unchanged_values_return_no_changes_and_dispatch_nothing(): void
    {
        $task = Task::factory()->create(['title' => 'Same', 'due_on' => '2026-12-24']);
        Event::fake([TaskUpdated::class]);

        $changes = app(UpdateTask::class)->handle(User::factory()->admin()->create(), $task, [
            'title' => 'Same',
            'due_on' => '2026-12-24',
        ]);

        $this->assertSame([], $changes);
        Event::assertNotDispatched(TaskUpdated::class);
    }

    public function test_completing_a_task_records_when_and_reopening_clears_it(): void
    {
        $this->freezeTime();
        $task = Task::factory()->inProgress()->create();
        $admin = User::factory()->admin()->create();
        $update = app(UpdateTask::class);

        $update->handle($admin, $task, ['status' => TaskStatus::Completed->value]);
        $this->assertSame(now()->toDateTimeString(), $task->refresh()->completed_at?->toDateTimeString());

        $update->handle($admin, $task, ['status' => TaskStatus::InProgress->value]);
        $this->assertNull($task->refresh()->completed_at);
    }

    public function test_client_creator_changes_the_title_and_a_sanitized_client_description(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->for($client, 'creator')->create();

        app(UpdateTask::class)->handle($client, $task, [
            'title' => 'Renamed',
            'client_description' => '<p style="color:red">Updated<img src=x onerror=alert(1)></p>',
        ]);

        $task->refresh();
        $this->assertSame('Renamed', $task->title);
        $this->assertSame('<p>Updated</p>', $task->client_description);
    }

    public function test_subcontractor_moves_the_status_to_quality_assurance(): void
    {
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $task = $this->taskIn($project);

        app(UpdateTask::class)->handle($subcontractor, $task, ['status' => TaskStatus::QualityAssurance->value]);

        $this->assertSame(TaskStatus::QualityAssurance, $task->refresh()->status);
    }

    public function test_forbids_a_subcontractor_from_completing_a_task(): void
    {
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $task = $this->taskIn($project);

        $this->assertDeniedAsForbidden(fn () => app(UpdateTask::class)->handle($subcontractor, $task, ['status' => TaskStatus::Completed->value]));
        $this->assertSame(TaskStatus::NotStarted, $task->refresh()->status);
    }

    /**
     * @return array<string, array{UserType, array<string, mixed>}>
     */
    public static function fieldsOutsideTheAllowlist(): array
    {
        return [
            'client hides from subs' => [UserType::Client, ['title' => 'Ok', 'hidden_from_subcontractors' => false]],
            'client changes status' => [UserType::Client, ['status' => 'completed']],
            'client writes the sub description' => [UserType::Client, ['subcontractor_description' => '<p>x</p>']],
            'sub changes priority' => [UserType::Subcontractor, ['status' => 'qa', 'priority' => 3]],
            'sub writes the client description' => [UserType::Subcontractor, ['client_description' => '<p>x</p>']],
            'sub unhides from clients' => [UserType::Subcontractor, ['hidden_from_clients' => false]],
            'client sets the creator' => [UserType::Client, ['creator_id' => 1]],
        ];
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    #[DataProvider('fieldsOutsideTheAllowlist')]
    public function test_rejects_the_whole_update_when_a_field_is_outside_the_creators_allowlist(UserType $type, array $changes): void
    {
        $project = Project::factory()->create();
        $creator = $this->userOfType($type, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->for($creator, 'creator')->create(['title' => 'Original']);
        $before = $task->fresh()?->getAttributes();

        $this->assertDeniedAsForbidden(fn () => app(UpdateTask::class)->handle($creator, $task, $changes));
        $this->assertSame($before, $task->fresh()?->getAttributes());
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function fieldsWithTheirOwnActions(): array
    {
        return [
            'assignees' => ['assignees', [1]],
            'tags' => ['tags', [1]],
            'position' => ['position', 3],
        ];
    }

    #[DataProvider('fieldsWithTheirOwnActions')]
    public function test_rejects_fields_that_have_their_own_action(string $field, mixed $value): void
    {
        $task = Task::factory()->create();

        $this->assertDeniedAsForbidden(fn () => app(UpdateTask::class)->handle(User::factory()->admin()->create(), $task, [$field => $value]));
    }

    public function test_hides_a_task_that_is_hidden_from_clients(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $task = Task::factory()->for(TaskList::factory()->for($project))->for($client, 'creator')->hiddenFromClients()->create();

        $this->assertDeniedAsNotFound(fn () => app(UpdateTask::class)->handle($client, $task, ['title' => 'Renamed']));
    }

    public function test_rejects_an_invalid_status(): void
    {
        $task = Task::factory()->create();

        $this->expectException(ValidationException::class);

        app(UpdateTask::class)->handle(User::factory()->admin()->create(), $task, ['status' => 'archived']);
    }

    public function test_rejects_a_list_in_another_project(): void
    {
        $task = Task::factory()->create();
        $otherList = TaskList::factory()->create();

        try {
            app(UpdateTask::class)->handle(User::factory()->admin()->create(), $task, ['task_list_id' => $otherList->id]);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('task_list_id', $exception->errors());
        }

        $this->assertNotSame($otherList->id, $task->refresh()->task_list_id);
    }

    public function test_moving_to_another_list_in_the_project_puts_the_task_last(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $toList = TaskList::factory()->for($project)->create();
        Task::factory()->for($toList)->create(['position' => 2]);

        app(UpdateTask::class)->handle(User::factory()->admin()->create(), $task, ['task_list_id' => $toList->id]);

        $task->refresh();
        $this->assertSame($toList->id, $task->task_list_id);
        $this->assertSame(3, $task->position);
    }

    public function test_hiding_a_task_from_subcontractors_unassigns_only_them(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $client = $this->userOfType(UserType::Client, $project);
        $admin = User::factory()->admin()->create();
        $task->assignees()->attach([$subcontractor->id, $client->id, $admin->id]);

        app(UpdateTask::class)->handle($admin, $task, ['hidden_from_subcontractors' => true]);

        $this->assertEqualsCanonicalizing([$client->id, $admin->id], $task->assignees()->pluck('users.id')->all());
    }

    public function test_moving_to_a_list_hidden_from_clients_unassigns_clients(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $hiddenList = TaskList::factory()->for($project)->hiddenFromClients()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $task->assignees()->attach([$client->id, $subcontractor->id]);

        app(UpdateTask::class)->handle(User::factory()->admin()->create(), $task, ['task_list_id' => $hiddenList->id]);

        $this->assertSame([$subcontractor->id], $task->assignees()->pluck('users.id')->all());
    }
}
