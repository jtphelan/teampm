<?php

namespace Tests\Feature\Actions\Projects;

use App\Actions\Projects\RemoveProjectMember;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class RemoveProjectMemberTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_removes_the_member_and_unassigns_them_from_every_task_in_the_project(): void
    {
        $project = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $task = $this->taskIn($project);
        $trashedTask = $this->taskIn($project);
        $task->assignees()->attach($subcontractor);
        $trashedTask->assignees()->attach($subcontractor);
        $trashedTask->delete();

        app(RemoveProjectMember::class)->handle($project, $subcontractor, User::factory()->admin()->create());

        $this->assertFalse($project->members()->whereKey($subcontractor->id)->exists());
        $this->assertDatabaseMissing('task_user', ['user_id' => $subcontractor->id]);
    }

    public function test_keeps_assignments_in_other_projects(): void
    {
        $project = Project::factory()->create();
        $otherProject = Project::factory()->create();
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);
        $otherProject->members()->attach($subcontractor);
        $otherTask = $this->taskIn($otherProject);
        $otherTask->assignees()->attach($subcontractor);

        app(RemoveProjectMember::class)->handle($project, $subcontractor, User::factory()->admin()->create());

        $this->assertDatabaseHas('task_user', ['task_id' => $otherTask->id, 'user_id' => $subcontractor->id]);
        $this->assertTrue($otherProject->members()->whereKey($subcontractor->id)->exists());
    }

    public function test_rejects_an_admin(): void
    {
        $project = Project::factory()->create();
        $otherAdmin = User::factory()->admin()->create();

        $this->expectException(ValidationException::class);

        app(RemoveProjectMember::class)->handle($project, $otherAdmin, User::factory()->admin()->create());
    }

    public function test_forbids_members_who_are_not_admins(): void
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $subcontractor = $this->userOfType(UserType::Subcontractor, $project);

        $this->assertDeniedAsForbidden(fn () => app(RemoveProjectMember::class)->handle($project, $subcontractor, $client));
        $this->assertTrue($project->members()->whereKey($subcontractor->id)->exists());
    }
}
