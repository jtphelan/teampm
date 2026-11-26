<?php

namespace Tests\Feature\Policies;

use App\Enums\UserType;
use App\Models\Tag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class TagPolicyTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    /**
     * @return array<string, array{string, UserType, string}>
     */
    public static function abilityMatrix(): array
    {
        $cases = [
            'viewAny: admin' => ['viewAny', UserType::Admin, 'allowed'],
            'viewAny: client' => ['viewAny', UserType::Client, 'allowed'],
            'viewAny: sub' => ['viewAny', UserType::Subcontractor, 'allowed'],
        ];

        foreach (['create', 'update', 'delete'] as $ability) {
            $cases["{$ability}: admin"] = [$ability, UserType::Admin, 'allowed'];
            $cases["{$ability}: client"] = [$ability, UserType::Client, 'not found'];
            $cases["{$ability}: sub"] = [$ability, UserType::Subcontractor, 'not found'];
        }

        return $cases;
    }

    #[DataProvider('abilityMatrix')]
    public function test_everyone_sees_tags_and_only_admins_manage_them(string $ability, UserType $type, string $expected): void
    {
        $user = $this->userOfType($type);
        $arguments = in_array($ability, ['viewAny', 'create'], true) ? Tag::class : Tag::factory()->create();

        $this->assertSame($expected, $this->outcome($user, $ability, $arguments));
    }
}
