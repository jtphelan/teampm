<?php

namespace Tests\Feature\Policies;

use App\Enums\UserType;
use App\Models\Invitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class InvitationPolicyTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    /**
     * @return array<string, array{string, UserType, string}>
     */
    public static function abilityMatrix(): array
    {
        $cases = [];

        foreach (['viewAny', 'create', 'delete'] as $ability) {
            $cases["{$ability}: admin"] = [$ability, UserType::Admin, 'allowed'];
            $cases["{$ability}: client"] = [$ability, UserType::Client, 'not found'];
            $cases["{$ability}: sub"] = [$ability, UserType::Subcontractor, 'not found'];
        }

        return $cases;
    }

    #[DataProvider('abilityMatrix')]
    public function test_only_admins_manage_invitations(string $ability, UserType $type, string $expected): void
    {
        $user = $this->userOfType($type);
        $arguments = $ability === 'delete' ? Invitation::factory()->create() : Invitation::class;

        $this->assertSame($expected, $this->outcome($user, $ability, $arguments));
    }
}
