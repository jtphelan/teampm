<?php

namespace Tests\Feature\Actions\Tasks;

use App\Actions\Tasks\MoveTask;
use App\Actions\Tasks\SyncTaskAssignees;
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

class MoveTaskTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_reorders_a_task_within_its_list_and_renumbers_the_list(): void
    {
        $list = TaskList::factory()->create();
        [$first, $second, $third] = $this->tasksIn($list, 3);
        Event::fake([TaskUpdated::class]);

        app(MoveTask::class)->handle(User::factory()->admin()->create(), $third, $list, 0);

        $this->assertSame([$third->id, $first->id, $second->id], $this->orderOf($list));
        $this->assertSame([0, 1, 2], $list->tasks()->pluck('position')->all());
        $this->assertSame(0, $third->position);
        Event::assertNotDispatched(TaskUpdated::class);
    }

    public function test_moves_a_task_to_another_list_and_renumbers_both_lists(): void
    {
        $project = Project::factory()->create();
        $fromList = TaskList::factory()->for($project)->create();
        $toList = TaskList::factory()->for($project)->create();
        [$staying, $moving, $alsoStaying] = $this->tasksIn($fromList, 3);
        [$target] = $this->tasksIn($toList, 1);
        $admin = User::factory()->admin()->create();
        Event::fake([TaskUpdated::class]);

        app(MoveTask::class)->handle($admin, $moving, $toList, 1);

        $this->assertSame([$staying->id, $alsoStaying->id], $this->orderOf($fromList));
        $this->assertSame([0, 1], $fromList->tasks()->pluck('position')->all());
        $this->assertSame([$target->id, $moving->id], $this->orderOf($toList));
        $this->assertSame($toList->id, $moving->refresh()->task_list_id);
        Event::assertDispatched(TaskUpdated::class, fn (TaskUpdated $event): bool => $event->task->is($moving)
            && $event->actor->is($admin)
            && $event->changes === ['task_list_id' => ['from' => $fromList->id, 'to' => $toList->id]]);
    }

    public function test_moving_into_a_list_hidden_from_clients_unassigns_the_client_assignee(): void
    {
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $hiddenList = TaskList::factory()->for($project)->hiddenFromClients()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $admin = User::factory()->admin()->create();
        $task->assignees()->attach([$client->id, $subcontractor->id]);

        app(MoveTask::class)->handle($admin, $task, $hiddenList, 0);

        $this->assertSame([$subcontractor->id], $task->assignees()->pluck('users.id')->all());

        $result = app(SyncTaskAssignees::class)->handle($admin, $task->refresh(), [$subcontractor->id, $admin->id]);

        $this->assertSame([$admin->id], $result['attached']);
        $this->assertEqualsCanonicalizing([$subcontractor->id, $admin->id], $task->assignees()->pluck('users.id')->all());
    }

    public function test_a_position_past_the_end_puts_the_task_last(): void
    {
        $list = TaskList::factory()->create();
        [$first, $second] = $this->tasksIn($list, 2);

        app(MoveTask::class)->handle(User::factory()->admin()->create(), $first, $list, 50);

        $this->assertSame([$second->id, $first->id], $this->orderOf($list));
        $this->assertSame(1, $first->refresh()->position);
    }

    public function test_rejects_a_list_in_another_project(): void
    {
        $list = TaskList::factory()->create();
        [$task] = $this->tasksIn($list, 1);

        $this->expectException(ValidationException::class);

        app(MoveTask::class)->handle(User::factory()->admin()->create(), $task, TaskList::factory()->create(), 0);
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
        $list = TaskList::factory()->for($project)->create();
        [$first, $second] = $this->tasksIn($list, 2);

        $this->assertDeniedAsForbidden(fn () => app(MoveTask::class)->handle($this->userOfType($type, $project), $second, $list, 0));
        $this->assertSame([$first->id, $second->id], $this->orderOf($list));
    }

    /**
     * @return list<Task>
     */
    private function tasksIn(TaskList $list, int $count): array
    {
        return array_values(Task::factory()
            ->for($list)
            ->count($count)
            ->sequence(fn ($sequence) => ['position' => $sequence->index])
            ->create()
            ->all());
    }

    /**
     * @return list<int>
     */
    private function orderOf(TaskList $list): array
    {
        return array_values($list->tasks()->orderBy('id')->pluck('id')->all());
    }
}
