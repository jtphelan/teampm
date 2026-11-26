<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed(): void
    {
        $this->actingAs($user = User::factory()->create());

        $this->get(route('profile.edit'))->assertOk();
    }

    public function test_profile_information_can_be_updated(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $response = Livewire::test('pages::settings.profile')
            ->set('name', 'Test User')
            ->set('email', 'test@example.com')
            ->set('current_password', 'password')
            ->call('updateProfileInformation');

        $response->assertHasNoErrors();
        $response->assertSet('current_password', '');

        $user->refresh();

        $this->assertEquals('Test User', $user->name);
        $this->assertEquals('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function missingOrWrongPasswords(): array
    {
        return [
            'no current password' => [null],
            'a wrong current password' => ['wrong-password'],
        ];
    }

    #[DataProvider('missingOrWrongPasswords')]
    public function test_changing_the_email_requires_the_current_password(?string $currentPassword): void
    {
        $user = User::factory()->create(['email' => 'original@example.com']);

        $this->actingAs($user);

        Livewire::test('pages::settings.profile')
            ->set('email', 'attacker@example.com')
            ->set('current_password', $currentPassword ?? '')
            ->call('updateProfileInformation')
            ->assertHasErrors(['current_password'])
            ->assertSet('current_password', '');

        $user->refresh();
        $this->assertSame('original@example.com', $user->email);
        $this->assertNotNull($user->email_verified_at);
    }

    public function test_the_current_password_field_is_shown_only_while_the_email_is_being_changed(): void
    {
        $user = User::factory()->create(['email' => 'original@example.com']);

        $this->actingAs($user);

        Livewire::test('pages::settings.profile')
            ->assertDontSee('Current password')
            ->set('email', 'new@example.com')
            ->assertSee('Current password')
            ->set('email', 'Original@Example.com')
            ->assertDontSee('Current password');
    }

    public function test_email_is_stored_in_lowercase_so_the_user_can_still_log_in(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        Livewire::test('pages::settings.profile')
            ->set('name', 'Test User')
            ->set('email', 'Test@Example.com')
            ->set('current_password', 'password')
            ->call('updateProfileInformation')
            ->assertHasNoErrors();

        $this->assertEquals('test@example.com', $user->refresh()->email);

        $this->post(route('logout'));

        $this->post(route('login.store'), [
            'email' => 'Test@Example.com',
            'password' => 'password',
        ]);

        $this->assertAuthenticatedAs($user);
    }

    public function test_email_must_be_unique_regardless_of_case(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $this->actingAs(User::factory()->create());

        Livewire::test('pages::settings.profile')
            ->set('name', 'Test User')
            ->set('email', 'Taken@Example.com')
            ->set('current_password', 'password')
            ->call('updateProfileInformation')
            ->assertHasErrors(['email']);
    }

    public function test_email_verification_status_is_unchanged_when_email_address_is_unchanged(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $response = Livewire::test('pages::settings.profile')
            ->set('name', 'Test User')
            ->set('email', $user->email)
            ->call('updateProfileInformation');

        $response->assertHasNoErrors();

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_profile_page_does_not_offer_account_deletion(): void
    {
        $this->actingAs(User::factory()->create());

        $response = $this->get(route('profile.edit'));

        $response->assertOk();
        $response->assertDontSee('Delete account');
    }
}
