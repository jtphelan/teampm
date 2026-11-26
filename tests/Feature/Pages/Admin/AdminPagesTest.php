<?php

namespace Tests\Feature\Pages\Admin;

use App\Enums\UserType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class AdminPagesTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function adminRoutes(): array
    {
        return [
            'companies' => ['admin.companies.index'],
            'people' => ['admin.people.index'],
            'tags' => ['admin.tags.index'],
        ];
    }

    #[DataProvider('adminRoutes')]
    public function test_guests_are_redirected_to_the_login_page(string $routeName): void
    {
        $this->get(route($routeName))->assertRedirect(route('login'));
    }

    #[DataProvider('adminRoutes')]
    public function test_admins_can_open_the_admin_page(string $routeName): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route($routeName))
            ->assertOk();
    }

    /**
     * @return array<string, array{string, UserType}>
     */
    public static function adminRoutesForNonAdmins(): array
    {
        $cases = [];

        foreach (self::adminRoutes() as $page => [$routeName]) {
            $cases["{$page}, client"] = [$routeName, UserType::Client];
            $cases["{$page}, subcontractor"] = [$routeName, UserType::Subcontractor];
        }

        return $cases;
    }

    #[DataProvider('adminRoutesForNonAdmins')]
    public function test_the_admin_page_does_not_exist_for_non_admins(string $routeName, UserType $type): void
    {
        $this->actingAs($this->userOfType($type))
            ->get(route($routeName))
            ->assertNotFound();
    }
}
