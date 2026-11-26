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
}
