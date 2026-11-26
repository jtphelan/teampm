<?php

namespace Tests\Feature\Pages\Time;

use App\Enums\UserType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class TimeIndexPageTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get(route('time.index'))->assertRedirect(route('login'));
    }

    /**
     * @return array<string, array{UserType}>
     */
    public static function timeTrackingTypes(): array
    {
        return [
            'admin' => [UserType::Admin],
            'subcontractor' => [UserType::Subcontractor],
        ];
    }

    #[DataProvider('timeTrackingTypes')]
    public function test_admins_and_subcontractors_can_open_their_time(UserType $type): void
    {
        $this->actingAs($this->userOfType($type))
            ->get(route('time.index'))
            ->assertOk();
    }

    public function test_time_does_not_exist_for_clients(): void
    {
        $this->actingAs($this->userOfType(UserType::Client))
            ->get(route('time.index'))
            ->assertNotFound();
    }
}
