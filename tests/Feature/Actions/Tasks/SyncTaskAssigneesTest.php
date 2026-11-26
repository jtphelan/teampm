<?php

namespace Tests\Feature\Actions\Tasks;

use App\Actions\Tasks\SyncTaskAssignees;
use App\Enums\UserType;
use App\Events\TaskAssigned;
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

class SyncTaskAssigneesTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_replaces_the_assignees_and_announces_only_the_new_ones(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $admin = User::factory()->admin()->create();
        $kept = $this->userOfType(UserType::Subcontractor, $project);
        $removed = $this->userOfType(UserType::Client, $project);
        $added = $this->userOfType(UserType::Client, $project);
        $task->assignees()->attach([$kept->id, $removed->id]);
        Event::fake([TaskAssigned::class]);

        $result = app(SyncTaskAssignees::class)->handle($admin, $task, [$kept->id, (string) $added->id]);

        $this->assertSame(['attached' => [$added->id], 'detached' => [$removed->id]], $result);
        $this->assertEqualsCanonicalizing([$kept->id, $added->id], $task->assignees()->pluck('users.id')->all());
        Event::assertDispatchedTimes(TaskAssigned::class, 1);
        Event::assertDispatched(TaskAssigned::class, fn (TaskAssigned $event): bool => $event->task->is($task)
            && $event->assignee->is($added)
            && $event->actor->is($admin));
    }

    public function test_rejects_a_deactivated_user(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $deactivated = User::factory()->subcontractor()->deactivated()->create();
        $project->members()->attach($deactivated);

        $this->expectException(ValidationException::class);

        app(SyncTaskAssignees::class)->handle(User::factory()->admin()->create(), $task, [$deactivated->id]);
    }

    public function test_rejects_a_subcontractor_who_is_not_a_member(): void
    {
        $task = Task::factory()->create();
        $outsider = User::factory()->subcontractor()->create();

        $this->expectException(ValidationException::class);

        app(SyncTaskAssignees::class)->handle(User::factory()->admin()->create(), $task, [$outsider->id]);
    }

    public function test_rejects_a_client_the_task_is_hidden_from_and_keeps_the_current_assignees(): void
    {
        $project = Project::factory()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->hiddenFromClients()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $task->assignees()->attach($subcontractor);
        Event::fake([TaskAssigned::class]);

        try {
            app(SyncTaskAssignees::class)->handle(User::factory()->admin()->create(), $task, [$client->id]);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('assignees', $exception->errors());
        }

        $this->assertSame([$subcontractor->id], $task->assignees()->pluck('users.id')->all());
        Event::assertNotDispatched(TaskAssigned::class);
    }

    public function test_rejects_an_unknown_user(): void
    {
        $task = Task::factory()->create();

        $this->expectException(ValidationException::class);

        app(SyncTaskAssignees::class)->handle(User::factory()->admin()->create(), $task, [999]);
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
    public function test_forbids_members_who_are_not_admins(UserType $type): void
    {
        $project = Project::factory()->create();
        $actor = $this->userOfType($type, $project);
        $task = $this->taskIn($project);

        $this->assertDeniedAsForbidden(fn () => app(SyncTaskAssignees::class)->handle($actor, $task, [$actor->id]));
        $this->assertDatabaseCount('task_user', 0);
    }
}
