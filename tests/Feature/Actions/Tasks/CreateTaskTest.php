<?php

namespace Tests\Feature\Actions\Tasks;

use App\Actions\Tasks\CreateTask;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Events\TaskAssigned;
use App\Events\TaskCreated;
use App\Models\Project;
use App\Models\Tag;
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

    public function test_client_task_keeps_priority_and_due_date_ignores_other_fields_and_starts_hidden_from_subcontractors(): void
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
        $this->assertSame(TaskPriority::High, $task->priority);
        $this->assertSame('2026-12-24', $task->due_on?->toDateString());
        $this->assertNull($task->estimated_minutes);
        $this->assertFalse($task->hidden_from_clients);
        $this->assertTrue($task->hidden_from_subcontractors);
        $this->assertSame($client->id, $task->creator_id);
        $this->assertSame($project->id, $task->project_id);
        $this->assertSame(0, $task->position);
        $this->assertNull($task->completed_at);
    }

    public function test_subcontractor_task_keeps_status_ignores_other_fields_and_starts_hidden_from_clients(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);

        $task = app(CreateTask::class)->handle($subcontractor, $list, [
            'title' => 'Found a bug',
            'subcontractor_description' => '<p>Details</p>',
            'client_description' => '<p>Injected</p>',
            'status' => 'in_progress',
            'priority' => TaskPriority::High->value,
            'due_on' => '2026-12-24',
            'hidden_from_clients' => false,
        ]);

        $task->refresh();
        $this->assertSame('<p>Details</p>', $task->subcontractor_description);
        $this->assertNull($task->client_description);
        $this->assertSame(TaskStatus::InProgress, $task->status);
        $this->assertSame(TaskPriority::Medium, $task->priority);
        $this->assertNull($task->due_on);
        $this->assertTrue($task->hidden_from_clients);
        $this->assertFalse($task->hidden_from_subcontractors);
    }

    public function test_rejects_a_completed_status_from_a_subcontractor_and_creates_nothing(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);

        try {
            app(CreateTask::class)->handle($subcontractor, $list, ['title' => 'Done already', 'status' => 'completed']);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }

        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_admin_creates_a_task_with_assignees_and_tags_and_each_assignee_hears_about_it(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $admin = User::factory()->admin()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $tags = Tag::factory()->count(2)->create();
        Event::fake([TaskAssigned::class]);

        $task = app(CreateTask::class)->handle($admin, $list, [
            'title' => 'Shoot the video',
            'assignees' => [(string) $client->id, (string) $subcontractor->id, (string) $client->id],
            'tags' => $tags->modelKeys(),
        ]);

        $this->assertEqualsCanonicalizing([$client->id, $subcontractor->id], $task->assignees()->pluck('users.id')->all());
        $this->assertEqualsCanonicalizing($tags->modelKeys(), $task->tags()->pluck('tags.id')->all());
        Event::assertDispatchedTimes(TaskAssigned::class, 2);
        Event::assertDispatched(TaskAssigned::class, fn (TaskAssigned $event): bool => $event->task->is($task)
            && $event->assignee->is($subcontractor)
            && $event->actor->is($admin));
    }

    /**
     * @return array<string, array{UserType, UserType}>
     */
    public static function creatorsAndAssigneesOfTheOtherSide(): array
    {
        return [
            'client assigning a subcontractor' => [UserType::Client, UserType::Subcontractor],
            'subcontractor assigning a client' => [UserType::Subcontractor, UserType::Client],
        ];
    }

    #[DataProvider('creatorsAndAssigneesOfTheOtherSide')]
    public function test_rejects_an_assignee_from_the_other_side_and_creates_nothing(UserType $creatorType, UserType $assigneeType): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $creator = $this->userOfType($creatorType, $project);
        $otherSide = $this->userOfType($assigneeType, $project);
        Event::fake([TaskCreated::class, TaskAssigned::class]);

        try {
            app(CreateTask::class)->handle($creator, $list, ['title' => 'Sneaky', 'assignees' => [$otherSide->id]]);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertSame(['Choose people who can be assigned to this task.'], $exception->errors()['assignees']);
        }

        $this->assertDatabaseCount('tasks', 0);
        $this->assertDatabaseCount('task_user', 0);
        Event::assertNothingDispatched();
    }

    /**
     * @return array<string, array{UserType, UserType}>
     */
    public static function creatorsAndAssigneesOfTheirOwnSide(): array
    {
        return [
            'client assigning an admin' => [UserType::Client, UserType::Admin],
            'client assigning a client' => [UserType::Client, UserType::Client],
            'subcontractor assigning an admin' => [UserType::Subcontractor, UserType::Admin],
            'subcontractor assigning a subcontractor' => [UserType::Subcontractor, UserType::Subcontractor],
        ];
    }

    #[DataProvider('creatorsAndAssigneesOfTheirOwnSide')]
    public function test_assigns_people_on_the_creators_side(UserType $creatorType, UserType $assigneeType): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $creator = $this->userOfType($creatorType, $project);
        $assignee = $this->userOfType($assigneeType, $project);

        $task = app(CreateTask::class)->handle($creator, $list, ['title' => 'Together', 'assignees' => [$assignee->id]]);

        $this->assertSame([$assignee->id], $task->assignees()->pluck('users.id')->all());
    }

    public function test_rejects_an_assignee_the_admins_hidden_flag_hides_the_task_from(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $client = $this->userOfType(UserType::Client, $project);

        try {
            app(CreateTask::class)->handle(User::factory()->admin()->create(), $list, [
                'title' => 'Internal',
                'hidden_from_clients' => true,
                'assignees' => [$client->id],
            ]);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('assignees', $exception->errors());
        }

        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_rejects_a_tag_that_does_not_exist_and_creates_neither_task_nor_tag(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $client = $this->userOfType(UserType::Client, $project);
        $tag = Tag::factory()->create();

        try {
            app(CreateTask::class)->handle($client, $list, ['title' => 'Tagged', 'tags' => [$tag->id, $tag->id + 1]]);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertSame(['Choose existing tags.'], $exception->errors()['tags']);
        }

        $this->assertDatabaseCount('tasks', 0);
        $this->assertDatabaseCount('tags', 1);
    }

    #[DataProvider('nonAdminTypes')]
    public function test_clients_and_subcontractors_tag_new_tasks_with_existing_tags(UserType $type): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $tag = Tag::factory()->create();

        $task = app(CreateTask::class)->handle($this->userOfType($type, $project), $list, ['title' => 'Tagged', 'tags' => [$tag->id]]);

        $this->assertSame([$tag->id], $task->tags()->pluck('tags.id')->all());
    }

    public function test_rejects_a_tag_only_tasks_hidden_from_the_client_carry(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $client = $this->userOfType(UserType::Client, $project);
        $subOnly = Tag::factory()->create();
        Task::factory()->for($list)->hiddenFromClients()->create()->tags()->attach($subOnly);

        try {
            app(CreateTask::class)->handle($client, $list, ['title' => 'Forged', 'tags' => [$subOnly->id]]);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertSame(['Choose existing tags.'], $exception->errors()['tags']);
        }

        $this->assertDatabaseMissing('tasks', ['title' => 'Forged']);
    }

    public function test_offers_a_client_the_active_admins_and_member_clients_only(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $client = $this->userOfType(UserType::Client, $project);
        $admin = $this->userOfType(UserType::Admin);
        $colleague = $this->userOfType(UserType::Client, $project);
        $this->userOfType(UserType::Subcontractor, $project);
        $this->userOfType(UserType::Client);
        $project->members()->attach(User::factory()->client($project->company)->deactivated()->create());

        $offered = app(CreateTask::class)->assignableUsers($client, $list)->modelKeys();

        $this->assertEqualsCanonicalizing([$client->id, $admin->id, $colleague->id], $offered);
    }

    public function test_offers_a_subcontractor_the_admins_and_member_subcontractors_only(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $admin = $this->userOfType(UserType::Admin);
        $this->userOfType(UserType::Client, $project);

        $offered = app(CreateTask::class)->assignableUsers($subcontractor, $list)->modelKeys();

        $this->assertEqualsCanonicalizing([$subcontractor->id, $admin->id], $offered);
    }

    public function test_offers_an_admin_nobody_the_chosen_hidden_flag_hides_the_task_from(): void
    {
        $project = Project::factory()->create();
        $list = TaskList::factory()->for($project)->create();
        $admin = $this->userOfType(UserType::Admin);
        $client = $this->userOfType(UserType::Client, $project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $createTask = app(CreateTask::class);

        $this->assertEqualsCanonicalizing([$admin->id, $client->id, $subcontractor->id], $createTask->assignableUsers($admin, $list)->modelKeys());
        $this->assertEqualsCanonicalizing([$admin->id, $subcontractor->id], $createTask->assignableUsers($admin, $list, ['hidden_from_clients' => true])->modelKeys());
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
