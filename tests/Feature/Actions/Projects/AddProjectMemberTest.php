<?php

namespace Tests\Feature\Actions\Projects;

use App\Actions\Projects\AddProjectMember;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class AddProjectMemberTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_admin_adds_a_subcontractor(): void
    {
        $project = Project::factory()->create();
        $subcontractor = User::factory()->subcontractor()->create();

        app(AddProjectMember::class)->handle($project, $subcontractor, User::factory()->admin()->create());

        $this->assertTrue($project->members()->whereKey($subcontractor->id)->exists());
    }

    public function test_admin_adds_a_client_of_the_projects_company(): void
    {
        $project = Project::factory()->create();
        $client = User::factory()->client($project->company)->create();

        app(AddProjectMember::class)->handle($project, $client, User::factory()->admin()->create());

        $this->assertTrue($project->members()->whereKey($client->id)->exists());
    }

    public function test_rejects_a_client_of_another_company(): void
    {
        $project = Project::factory()->create();
        $client = User::factory()->client()->create();

        $this->expectException(ValidationException::class);

        try {
            app(AddProjectMember::class)->handle($project, $client, User::factory()->admin()->create());
        } finally {
            $this->assertDatabaseMissing('project_user', ['project_id' => $project->id, 'user_id' => $client->id]);
        }
    }

    public function test_adding_an_existing_member_keeps_their_single_membership_and_star(): void
    {
        $this->freezeTime();
        $project = Project::factory()->create();
        $subcontractor = User::factory()->subcontractor()->create();
        $project->members()->attach($subcontractor, ['starred_at' => now()]);

        app(AddProjectMember::class)->handle($project, $subcontractor, User::factory()->admin()->create());

        $this->assertDatabaseCount('project_user', 1);
        $this->assertDatabaseHas('project_user', ['user_id' => $subcontractor->id, 'starred_at' => now()]);
    }

    public function test_rejects_an_admin(): void
    {
        $project = Project::factory()->create();
        $otherAdmin = User::factory()->admin()->create();

        $this->expectException(ValidationException::class);

        app(AddProjectMember::class)->handle($project, $otherAdmin, User::factory()->admin()->create());
    }

    public function test_rejects_a_deactivated_user(): void
    {
        $project = Project::factory()->create();
        $subcontractor = User::factory()->subcontractor()->deactivated()->create();

        $this->expectException(ValidationException::class);

        app(AddProjectMember::class)->handle($project, $subcontractor, User::factory()->admin()->create());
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
        $subcontractor = User::factory()->subcontractor()->create();

        $this->assertDeniedAsForbidden(fn () => app(AddProjectMember::class)->handle($project, $subcontractor, $actor));
        $this->assertFalse($project->members()->whereKey($subcontractor->id)->exists());
    }

    #[DataProvider('nonAdminTypes')]
    public function test_hides_the_project_from_non_members(UserType $type): void
    {
        $project = Project::factory()->create();
        $subcontractor = User::factory()->subcontractor()->create();

        $this->assertDeniedAsNotFound(fn () => app(AddProjectMember::class)->handle($project, $subcontractor, $this->userOfType($type)));
    }
}
