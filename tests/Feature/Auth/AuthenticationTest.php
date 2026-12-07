<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->get(route('login'));

        $response->assertOk();
    }

    public function test_users_can_authenticate_using_the_login_screen(): void
    {
        $user = User::factory()->create();

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticated();
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $response->assertSessionHasErrorsIn('email');

        $this->assertGuest();
    }

    public function test_passwordless_users_can_not_authenticate_with_any_password(): void
    {
        $user = User::factory()->passwordless()->create();

        foreach (['password', 'a-guessed-password'] as $password) {
            $this->post(route('login.store'), ['email' => $user->email, 'password' => $password])
                ->assertSessionHasErrors('email');
        }

        $this->assertGuest();
    }

    public function test_deactivated_users_can_not_authenticate_with_the_correct_password(): void
    {
        $user = User::factory()->deactivated()->create();

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response->assertSessionHasErrorsIn('email');
        $this->assertGuest();
    }

    public function test_deactivated_users_with_two_factor_enabled_are_not_sent_to_the_challenge(): void
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        $user = User::factory()->withTwoFactor()->deactivated()->create();

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response->assertSessionHasErrorsIn('email');
        $this->assertFalse(session()->has('login.id'));
        $this->assertGuest();
    }

    public function test_passkey_login_is_refused_for_deactivated_users(): void
    {
        $passkey = $this->passkeyFor(User::factory()->deactivated()->create());

        $this->assertFalse(Passkeys::allowsLogin(Request::create('/passkeys/login', 'POST'), $passkey));
    }

    public function test_passkey_login_is_allowed_for_active_users(): void
    {
        $passkey = $this->passkeyFor(User::factory()->create());

        $this->assertTrue(Passkeys::allowsLogin(Request::create('/passkeys/login', 'POST'), $passkey));
    }

    public function test_users_with_two_factor_enabled_are_redirected_to_two_factor_challenge(): void
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]);

        $user = User::factory()->withTwoFactor()->create();

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response->assertRedirect(route('two-factor.login'));
        $this->assertGuest();
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post(route('logout'));

        $response->assertRedirect(route('home'));

        $this->assertGuest();
    }

    private function passkeyFor(User $user): Passkey
    {
        /** @var Passkey $passkey */
        $passkey = $user->passkeys()->create([
            'name' => 'Laptop',
            'credential_id' => 'credential-'.$user->id,
            'credential' => ['type' => 'public-key'],
        ]);

        return $passkey;
    }
}
