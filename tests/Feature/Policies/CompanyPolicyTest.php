<?php

namespace Tests\Feature\Policies;

use App\Enums\UserType;
use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class CompanyPolicyTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    /**
     * @return array<string, array{string, UserType, string}>
     */
    public static function abilityMatrix(): array
    {
        $cases = [];

        foreach (['viewAny', 'view', 'create', 'update'] as $ability) {
            $cases["{$ability}: admin"] = [$ability, UserType::Admin, 'allowed'];
            $cases["{$ability}: client"] = [$ability, UserType::Client, 'not found'];
            $cases["{$ability}: sub"] = [$ability, UserType::Subcontractor, 'not found'];
        }

        return $cases;
    }

    #[DataProvider('abilityMatrix')]
    public function test_only_admins_manage_companies(string $ability, UserType $type, string $expected): void
    {
        $user = $this->userOfType($type);
        $arguments = in_array($ability, ['viewAny', 'create'], true) ? Company::class : Company::factory()->create();

        $this->assertSame($expected, $this->outcome($user, $ability, $arguments));
    }

    public function test_client_cannot_view_their_own_company_record(): void
    {
        $client = $this->userOfType(UserType::Client);

        $this->assertSame('not found', $this->outcome($client, 'view', $client->company));
    }
}
