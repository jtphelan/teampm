<?php

namespace Tests\Feature\Http\Middleware;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EnsureUserIsActiveTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_deactivated_user_is_signed_out_and_sent_to_the_login_page(): void
    {
        $user = User::factory()->deactivated()->create();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', __('Your account has been deactivated.'));

        $this->assertGuest();
    }

    public function test_a_deactivated_user_gets_401_on_json_requests(): void
    {
        $user = User::factory()->deactivated()->create();

        $this->actingAs($user)
            ->getJson(route('dashboard'))
            ->assertUnauthorized()
            ->assertJson(['message' => __('Your account has been deactivated.')]);

        $this->assertGuest();
    }

    public function test_a_user_deactivated_mid_session_is_signed_out_on_the_next_request(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('dashboard'))->assertOk();

        $user->forceFill(['deactivated_at' => now()])->save();

        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_active_users_are_let_through(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertOk();

        $this->assertAuthenticated();
    }
}
