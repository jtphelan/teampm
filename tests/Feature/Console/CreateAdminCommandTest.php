<?php

namespace Tests\Feature\Console;

use App\Enums\UserType;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class CreateAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_a_verified_active_admin_with_the_typed_password(): void
    {
        $this->artisan('users:create-admin', ['--name' => 'Ada Admin', '--email' => ' Ada@Example.com '])
            ->expectsQuestion('Password', 'correct-horse-battery')
            ->expectsQuestion('Confirm password', 'correct-horse-battery')
            ->expectsOutputToContain('Created admin ada@example.com.')
            ->assertSuccessful();

        $admin = User::query()->where('email', 'ada@example.com')->sole();
        $this->assertSame('Ada Admin', $admin->name);
        $this->assertSame(UserType::Admin, $admin->type);
        $this->assertTrue($admin->hasVerifiedEmail());
        $this->assertTrue($admin->isActive());
        $this->assertTrue(Hash::check('correct-horse-battery', $admin->password));
    }

    public function test_prompts_for_the_name_and_email_when_they_are_not_given(): void
    {
        $this->artisan('users:create-admin')
            ->expectsQuestion('Name', 'Grace Admin')
            ->expectsQuestion('Email', 'grace@example.com')
            ->expectsQuestion('Password', 'correct-horse-battery')
            ->expectsQuestion('Confirm password', 'correct-horse-battery')
            ->assertSuccessful();

        $this->assertDatabaseHas('users', ['email' => 'grace@example.com', 'name' => 'Grace Admin', 'type' => UserType::Admin->value]);
    }

    public function test_refuses_mismatched_passwords_and_creates_nobody(): void
    {
        $this->artisan('users:create-admin', ['--name' => 'Ada Admin', '--email' => 'ada@example.com'])
            ->expectsQuestion('Password', 'correct-horse-battery')
            ->expectsQuestion('Confirm password', 'something-else-entirely')
            ->expectsOutputToContain('confirmation does not match')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_refuses_an_email_that_already_has_an_account(): void
    {
        User::factory()->client()->create(['email' => 'taken@example.com']);

        $this->artisan('users:create-admin', ['--name' => 'Ada Admin', '--email' => 'Taken@Example.com', '--send-reset-link' => true])
            ->expectsOutputToContain('has already been taken')
            ->assertFailed();

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseMissing('users', ['type' => UserType::Admin->value]);
    }

    public function test_send_reset_link_needs_no_interaction_and_emails_a_reset_link(): void
    {
        Notification::fake([ResetPassword::class]);

        $this->artisan('users:create-admin', [
            '--name' => 'Ada Admin',
            '--email' => 'ada@example.com',
            '--send-reset-link' => true,
            '--no-interaction' => true,
        ])
            ->expectsOutputToContain('Emailed a password reset link to ada@example.com.')
            ->assertSuccessful();

        $admin = User::query()->where('email', 'ada@example.com')->sole();
        $this->assertSame(UserType::Admin, $admin->type);
        $this->assertTrue($admin->hasVerifiedEmail());
        Notification::assertSentTo($admin, ResetPassword::class);
    }

    public function test_refuses_to_run_without_interaction_unless_a_reset_link_is_sent(): void
    {
        $this->artisan('users:create-admin', ['--name' => 'Ada Admin', '--email' => 'ada@example.com', '--no-interaction' => true])
            ->expectsOutputToContain('--send-reset-link')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }
}
