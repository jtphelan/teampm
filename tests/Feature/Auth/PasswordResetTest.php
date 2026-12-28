<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Features;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::resetPasswords());
    }

    public function test_reset_password_link_screen_can_be_rendered(): void
    {
        $response = $this->get(route('password.request'));

        $response->assertOk();
    }

    public function test_reset_password_link_can_be_requested(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.request'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_known_and_unknown_emails_get_the_same_response(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $known = $this->from(route('password.request'))->post(route('password.email'), ['email' => $user->email]);
        $unknown = $this->from(route('password.request'))->post(route('password.email'), ['email' => 'nobody@example.com']);
        $throttledByTheBroker = $this->from(route('password.request'))->post(route('password.email'), ['email' => $user->email]);

        foreach ([$known, $unknown, $throttledByTheBroker] as $response) {
            $response->assertRedirect(route('password.request'))
                ->assertSessionHasNoErrors()
                ->assertSessionHas('status', 'If an account exists for that email address, we have emailed a password reset link.');
        }

        Notification::assertSentToTimes($user, ResetPassword::class, 1);
    }

    public function test_known_and_unknown_emails_get_the_same_json_response(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $known = $this->postJson(route('password.email'), ['email' => $user->email]);
        $unknown = $this->postJson(route('password.email'), ['email' => 'nobody@example.com']);

        $known->assertOk();
        $unknown->assertOk();
        $this->assertSame($known->json(), $unknown->json());
    }

    public function test_reset_link_requests_are_throttled_per_email_and_ip(): void
    {
        Notification::fake();
        config(['auth.timebox_duration' => 0]);

        foreach (range(1, 5) as $attempt) {
            $this->post(route('password.email'), ['email' => 'nobody@example.com'])->assertRedirect();
        }

        $this->post(route('password.email'), ['email' => 'nobody@example.com'])->assertTooManyRequests();
        $this->post(route('password.email'), ['email' => 'someone-else@example.com'])->assertRedirect();
    }

    public function test_reset_link_requests_are_throttled_per_ip_across_emails(): void
    {
        Notification::fake();
        config(['auth.timebox_duration' => 0]);

        foreach (range(1, 20) as $attempt) {
            $this->post(route('password.email'), ['email' => "person-{$attempt}@example.com"])->assertRedirect();
        }

        $this->post(route('password.email'), ['email' => 'person-21@example.com'])->assertTooManyRequests();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->post(route('password.email'), ['email' => 'person-21@example.com'])
            ->assertRedirect();
    }

    public function test_reset_password_screen_can_be_rendered(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.request'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
            $response = $this->get(route('password.reset', $notification->token));

            $response->assertOk();

            return true;
        });
    }

    public function test_password_can_be_reset_with_valid_token(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post(route('password.request'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
            $response = $this->post(route('password.update'), [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'password',
                'password_confirmation' => 'password',
            ]);

            $response
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('login', absolute: false));

            return true;
        });
    }

    public function test_a_passwordless_user_sets_a_password_through_a_reset_and_can_then_log_in(): void
    {
        Notification::fake();

        $user = User::factory()->passwordless()->create();

        $this->post(route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
            $this->post(route('password.update'), [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'a-new-secret-password',
                'password_confirmation' => 'a-new-secret-password',
            ])->assertSessionHasNoErrors();

            return true;
        });

        $this->assertTrue($user->fresh()?->hasPassword());

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'a-new-secret-password'])
            ->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($user);
    }

    public function test_resetting_the_password_signs_the_user_out_of_every_session(): void
    {
        Notification::fake();

        $user = User::factory()->create(['remember_token' => 'old-remember-token']);
        $bystander = User::factory()->create();
        $this->storeSession('laptop', $user);
        $this->storeSession('bystander-device', $bystander);

        $this->post(route('password.request'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
            $this->post(route('password.update'), [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])->assertSessionHasNoErrors();

            return true;
        });

        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->assertDatabaseHas('sessions', ['id' => 'bystander-device']);
        $this->assertNotSame('old-remember-token', $user->refresh()->remember_token);
    }

    private function storeSession(string $id, User $user): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => '',
            'last_activity' => now()->getTimestamp(),
        ]);
    }
}
