<?php

namespace Tests\Feature\Policies;

use App\Enums\UserType;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class ProjectPolicyTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    /**
     * @return array<string, array{UserType, bool, string}>
     */
    public static function viewMatrix(): array
    {
        return [
            'admin, not a member' => [UserType::Admin, false, 'allowed'],
            'client member' => [UserType::Client, true, 'allowed'],
            'client, not a member' => [UserType::Client, false, 'not found'],
            'sub member' => [UserType::Subcontractor, true, 'allowed'],
            'sub, not a member' => [UserType::Subcontractor, false, 'not found'],
        ];
    }

    #[DataProvider('viewMatrix')]
    public function test_view_requires_membership_unless_admin(UserType $type, bool $isMember, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $isMember ? $this->userOfType($type, $project) : $this->userOfType($type);

        $this->assertSame($expected, $this->outcome($user, 'view', $project));
    }

    #[DataProvider('viewMatrix')]
    public function test_star_follows_view(UserType $type, bool $isMember, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $isMember ? $this->userOfType($type, $project) : $this->userOfType($type);

        $this->assertSame($expected, $this->outcome($user, 'star', $project));
    }

    public function test_client_of_the_projects_company_who_is_not_a_member_cannot_view_it(): void
    {
        $project = Project::factory()->create();
        $client = User::factory()->client($project->company)->create();

        $this->assertSame('not found', $this->outcome($client, 'view', $project));
    }

    /**
     * @return array<string, array{UserType}>
     */
    public static function userTypes(): array
    {
        return [
            'admin' => [UserType::Admin],
            'client' => [UserType::Client],
            'subcontractor' => [UserType::Subcontractor],
        ];
    }

    #[DataProvider('userTypes')]
    public function test_deactivated_users_are_denied_everything(UserType $type): void
    {
        $project = Project::factory()->create();
        $user = $this->userOfType($type, $project);
        $user->forceFill(['deactivated_at' => now()])->save();

        $this->assertSame('not found', $this->outcome($user, 'view', $project));
        $this->assertSame('not found', $this->outcome($user, 'viewAny', Project::class));
    }

    #[DataProvider('userTypes')]
    public function test_everyone_may_list_projects(UserType $type): void
    {
        $user = $this->userOfType($type);

        $this->assertSame('allowed', $this->outcome($user, 'viewAny', Project::class));
    }

    /**
     * @return array<string, array{UserType, string}>
     */
    public static function createMatrix(): array
    {
        return [
            'admin' => [UserType::Admin, 'allowed'],
            'client' => [UserType::Client, 'forbidden'],
            'subcontractor' => [UserType::Subcontractor, 'forbidden'],
        ];
    }

    #[DataProvider('createMatrix')]
    public function test_only_admins_create_projects(UserType $type, string $expected): void
    {
        $user = $this->userOfType($type);

        $this->assertSame($expected, $this->outcome($user, 'create', Project::class));
    }

    /**
     * @return array<string, array{string, UserType, bool, string}>
     */
    public static function adminOnlyAbilities(): array
    {
        $cases = [];

        foreach (['update', 'archive', 'manageMembers'] as $ability) {
            $cases["{$ability}: admin"] = [$ability, UserType::Admin, false, 'allowed'];
            $cases["{$ability}: client member"] = [$ability, UserType::Client, true, 'forbidden'];
            $cases["{$ability}: sub member"] = [$ability, UserType::Subcontractor, true, 'forbidden'];
            $cases["{$ability}: client, not a member"] = [$ability, UserType::Client, false, 'not found'];
            $cases["{$ability}: sub, not a member"] = [$ability, UserType::Subcontractor, false, 'not found'];
        }

        return $cases;
    }

    #[DataProvider('adminOnlyAbilities')]
    public function test_admin_only_abilities(string $ability, UserType $type, bool $isMember, string $expected): void
    {
        $project = Project::factory()->create();
        $user = $isMember ? $this->userOfType($type, $project) : $this->userOfType($type);

        $this->assertSame($expected, $this->outcome($user, $ability, $project));
    }
}
