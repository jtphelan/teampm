<?php

namespace Tests\Feature\Projects\Actions\TaskLists;

use App\Actions\TaskLists\UpdateTaskList;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class UpdateTaskListTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_admin_renames_a_list_and_gets_only_the_changed_fields_back(): void
    {
        $list = TaskList::factory()->create(['name' => 'Launch prep', 'description' => 'Before go-live']);

        $diff = app(UpdateTaskList::class)->handle(User::factory()->admin()->create(), $list, [
            'name' => ' Go-live ',
            'description' => 'Before go-live',
            'position' => 12,
        ]);

        $this->assertSame(['name' => ['from' => 'Launch prep', 'to' => 'Go-live']], $diff);
        $this->assertSame('Go-live', $list->refresh()->name);
        $this->assertSame(0, $list->position);
    }

    public function test_hiding_a_list_from_clients_unassigns_its_clients_on_every_task_including_trashed_ones(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $otherList = TaskList::factory()->for($project)->create();
        $task = Task::factory()->for($list)->create();
        $trashedTask = Task::factory()->for($list)->create();
        $otherTask = Task::factory()->for($otherList)->create();
        $client = $this->userOfType(UserType::Client, $project);
        $sub = $this->userOfType(UserType::Subcontractor, $project);
        $admin = User::factory()->admin()->create();
        $task->assignees()->attach([$client->id, $sub->id, $admin->id]);
        $trashedTask->assignees()->attach($client);
        $otherTask->assignees()->attach($client);
        $trashedTask->delete();

        app(UpdateTaskList::class)->handle($admin, $list, ['hidden_from_clients' => true]);

        $this->assertTrue($list->refresh()->hidden_from_clients);
        $this->assertEqualsCanonicalizing([$sub->id, $admin->id], $task->assignees()->pluck('users.id')->all());
        $this->assertSame([], $trashedTask->assignees()->pluck('users.id')->all());
        $this->assertSame([$client->id], $otherTask->assignees()->pluck('users.id')->all());
    }

    public function test_unhiding_a_list_leaves_assignees_alone(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->hiddenFromSubcontractors()->create();
        $task = Task::factory()->for($list)->create();
        $client = $this->userOfType(UserType::Client, $project);
        $task->assignees()->attach($client);

        app(UpdateTaskList::class)->handle(User::factory()->admin()->create(), $list, ['hidden_from_subcontractors' => false]);

        $this->assertFalse($list->refresh()->hidden_from_subcontractors);
        $this->assertSame([$client->id], $task->assignees()->pluck('users.id')->all());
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
    public function test_members_are_forbidden_from_changing_a_list(UserType $type): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create(['name' => 'Launch prep']);

        $this->assertDeniedAsForbidden(fn () => app(UpdateTaskList::class)->handle(
            $this->userOfType($type, $project),
            $list,
            ['name' => 'Renamed', 'hidden_from_clients' => true],
        ));

        $this->assertSame('Launch prep', $list->refresh()->name);
        $this->assertFalse($list->hidden_from_clients);
    }

    public function test_a_client_gets_404_for_a_list_hidden_from_clients(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->hiddenFromClients()->create();

        $this->assertDeniedAsNotFound(fn () => app(UpdateTaskList::class)->handle(
            $this->userOfType(UserType::Client, $project),
            $list,
            ['hidden_from_clients' => false],
        ));
    }
}
