<?php

namespace Tests\Feature\Actions\Comments;

use App\Actions\Comments\NotifiableUsers;
use App\Enums\Side;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class NotifiableUsersTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    public function test_client_side_includes_active_admins_and_client_members_only(): void
    {
        $project = Project::factory()->create();
        $admin = User::factory()->admin()->create(['name' => 'Alex Admin']);
        $task = Task::factory()->for(TaskList::factory()->for($project))->for($admin, 'creator')->create();
        $client = $this->userOfType(UserType::Client, $project);
        $client->forceFill(['name' => 'Casey Client'])->save();
        User::factory()->admin()->deactivated()->create();
        $this->userOfType(UserType::Subcontractor, $project);
        User::factory()->client($project->company)->create();
        $deactivatedClient = User::factory()->client($project->company)->deactivated()->create();
        $project->members()->attach($deactivatedClient);

        $users = app(NotifiableUsers::class)->for($task, Side::Client);

        $this->assertSame([$admin->id, $client->id], $users->modelKeys());
    }

    public function test_subcontractor_side_includes_active_admins_and_subcontractor_members_only(): void
    {
        $project = Project::factory()->create();
        $admin = User::factory()->admin()->create(['name' => 'Alex Admin']);
        $task = Task::factory()->for(TaskList::factory()->for($project))->for($admin, 'creator')->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $subcontractor->forceFill(['name' => 'Sam Sub'])->save();
        $this->userOfType(UserType::Client, $project);
        User::factory()->subcontractor()->create();

        $users = app(NotifiableUsers::class)->for($task, Side::Subcontractor);

        $this->assertSame([$admin->id, $subcontractor->id], $users->modelKeys());
    }

    public function test_excludes_members_the_task_is_hidden_from(): void
    {
        $project = Project::factory()->create();
        $admin = User::factory()->admin()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project))->for($admin, 'creator')->hiddenFromSubcontractors()->create();
        $this->userOfType(UserType::Subcontractor, $project);

        $users = app(NotifiableUsers::class)->for($task, Side::Subcontractor);

        $this->assertSame([$admin->id], $users->modelKeys());
    }

    public function test_excludes_members_the_tasks_list_is_hidden_from(): void
    {
        $project = Project::factory()->create();
        $admin = User::factory()->admin()->create();
        $task = Task::factory()->for(TaskList::factory()->for($project)->hiddenFromClients())->for($admin, 'creator')->create();
        $this->userOfType(UserType::Client, $project);

        $users = app(NotifiableUsers::class)->for($task, Side::Client);

        $this->assertSame([$admin->id], $users->modelKeys());
    }

    public function test_defaults_are_the_sides_assignees_and_the_project_owner_without_the_author(): void
    {
        $owner = User::factory()->admin()->create();
        $project = Project::factory()->create(['owner_id' => $owner->id]);
        $task = Task::factory()->for(TaskList::factory()->for($project))->for($owner, 'creator')->create();
        $author = $this->userOfType(UserType::Client, $project);
        $assignedClient = $this->userOfType(UserType::Client, $project);
        $assignedSubcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $this->userOfType(UserType::Client, $project);
        User::factory()->admin()->create();
        $task->assignees()->attach([$author->id, $assignedClient->id, $assignedSubcontractor->id]);

        $defaults = app(NotifiableUsers::class)->defaultsFor($task, Side::Client, $author);

        $this->assertEqualsCanonicalizing([$owner->id, $assignedClient->id], $defaults->modelKeys());
    }

    public function test_defaults_leave_out_an_owner_who_is_the_author(): void
    {
        $owner = User::factory()->admin()->create();
        $project = Project::factory()->create(['owner_id' => $owner->id]);
        $task = Task::factory()->for(TaskList::factory()->for($project))->for($owner, 'creator')->create();

        $defaults = app(NotifiableUsers::class)->defaultsFor($task, Side::Subcontractor, $owner);

        $this->assertSame([], $defaults->modelKeys());
    }
}
