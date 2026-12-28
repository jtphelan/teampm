<?php

namespace Tests\Feature\Policies;

use App\Enums\UserType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class UserPolicyTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    /**
     * @return array<string, array{string, UserType, string}>
     */
    public static function abilityMatrix(): array
    {
        $cases = [];

        foreach (['viewAny', 'view', 'create', 'update', 'deactivate'] as $ability) {
            $cases["{$ability}: admin"] = [$ability, UserType::Admin, 'allowed'];
            $cases["{$ability}: client"] = [$ability, UserType::Client, 'not found'];
            $cases["{$ability}: sub"] = [$ability, UserType::Subcontractor, 'not found'];
        }

        return $cases;
    }

    #[DataProvider('abilityMatrix')]
    public function test_only_admins_manage_people(string $ability, UserType $type, string $expected): void
    {
        $user = $this->userOfType($type);
        $arguments = in_array($ability, ['viewAny', 'create'], true) ? User::class : User::factory()->subcontractor()->create();

        $this->assertSame($expected, $this->outcome($user, $ability, $arguments));
    }

    public function test_admin_cannot_deactivate_themselves(): void
    {
        $admin = User::factory()->admin()->create();

        $this->assertSame('forbidden', $this->outcome($admin, 'deactivate', $admin));
    }

    /**
     * @return array<string, array{UserType, UserType, string}>
     */
    public static function profileMatrix(): array
    {
        return [
            'admin viewing an admin' => [UserType::Admin, UserType::Admin, 'allowed'],
            'admin viewing a client' => [UserType::Admin, UserType::Client, 'allowed'],
            'admin viewing a sub' => [UserType::Admin, UserType::Subcontractor, 'allowed'],
            'client viewing an admin' => [UserType::Client, UserType::Admin, 'allowed'],
            'client viewing a client' => [UserType::Client, UserType::Client, 'allowed'],
            'client viewing a sub' => [UserType::Client, UserType::Subcontractor, 'not found'],
            'sub viewing an admin' => [UserType::Subcontractor, UserType::Admin, 'allowed'],
            'sub viewing a client' => [UserType::Subcontractor, UserType::Client, 'not found'],
            'sub viewing a sub' => [UserType::Subcontractor, UserType::Subcontractor, 'allowed'],
        ];
    }

    #[DataProvider('profileMatrix')]
    public function test_people_see_the_profiles_of_people_they_may_see_unmasked(UserType $viewerType, UserType $personType, string $expected): void
    {
        $viewer = $this->userOfType($viewerType);
        $person = $this->userOfType($personType);

        $this->assertSame($expected, $this->outcome($viewer, 'viewProfile', $person));
    }

    #[DataProvider('nonAdminTypes')]
    public function test_everyone_may_see_their_own_profile(UserType $type): void
    {
        $user = $this->userOfType($type);

        $this->assertSame('allowed', $this->outcome($user, 'viewProfile', $user));
    }

    /**
     * @return array<string, array{UserType}>
     */
    public static function nonAdminTypes(): array
    {
        return [
            'client' => [UserType::Client],
            'sub' => [UserType::Subcontractor],
        ];
    }

    public function test_deactivated_users_see_no_profiles(): void
    {
        $deactivated = User::factory()->admin()->deactivated()->create();

        $this->assertSame('not found', $this->outcome($deactivated, 'viewProfile', User::factory()->admin()->create()));
    }
}
