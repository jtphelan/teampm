<?php

namespace Tests\Feature\Pages;

use App\Enums\UserType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class MyWorkPageTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get(route('my-work'))->assertRedirect(route('login'));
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
    public function test_every_user_type_can_open_my_work(UserType $type): void
    {
        $this->actingAs($this->userOfType($type))
            ->get(route('my-work'))
            ->assertOk();
    }
}
