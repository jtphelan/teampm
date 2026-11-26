<?php

namespace App\Console\Commands;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Enums\UserType;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

#[Signature('users:create-admin
    {--name= : The admin\'s full name}
    {--email= : The admin\'s email address}
    {--send-reset-link : Give the account a random password and email a reset link instead of asking for one}')]
#[Description('Create a verified admin account (registration is off, so this is how the first admin is made)')]
class CreateAdmin extends Command
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Create an active, email-verified admin. The password is either typed at a hidden prompt (twice) or, with
     * --send-reset-link, replaced by a random one and a password reset link is emailed — the only mode that works
     * without interaction, and one that keeps passwords out of shell history.
     */
    public function handle(): int
    {
        $sendResetLink = (bool) $this->option('send-reset-link');

        if (! $sendResetLink && ! $this->input->isInteractive()) {
            $this->components->error('Run interactively to choose a password, or pass --send-reset-link.');

            return self::FAILURE;
        }

        $details = [
            'name' => trim((string) ($this->option('name') ?? text(label: 'Name', required: true))),
            'email' => Str::lower(trim((string) ($this->option('email') ?? text(label: 'Email', required: true)))),
        ];

        $detailsValidator = Validator::make($details, ['name' => $this->nameRules(), 'email' => $this->emailRules()]);

        if ($detailsValidator->fails()) {
            return $this->failWith($detailsValidator->errors()->all());
        }

        if ($sendResetLink) {
            $plainPassword = Str::password(32);
        } else {
            $passwordInput = [
                'password' => password(label: 'Password', required: true),
                'password_confirmation' => password(label: 'Confirm password', required: true),
            ];

            $passwordValidator = Validator::make($passwordInput, ['password' => $this->passwordRules()]);

            if ($passwordValidator->fails()) {
                return $this->failWith($passwordValidator->errors()->all());
            }

            $plainPassword = $passwordInput['password'];
        }

        $admin = new User([...$details, 'password' => $plainPassword]);
        $admin->forceFill(['type' => UserType::Admin, 'email_verified_at' => now()])->save();

        $this->components->info("Created admin {$admin->email}.");

        if ($sendResetLink) {
            $this->sendResetLink($admin);
        }

        return self::SUCCESS;
    }

    /**
     * Email the new admin a password reset link, or explain how to get one when mail isn't working yet.
     */
    private function sendResetLink(User $admin): void
    {
        $status = PasswordBroker::broker()->sendResetLink(['email' => $admin->email]);

        if ($status === PasswordBroker::RESET_LINK_SENT) {
            $this->components->info("Emailed a password reset link to {$admin->email}.");

            return;
        }

        $this->components->warn('The reset link was not sent ('.__($status).'). Once mail works, use "Forgot your password?" on the login page.');
    }

    /**
     * Print each validation message and fail.
     *
     * @param  array<array-key, string>  $errors
     */
    private function failWith(array $errors): int
    {
        foreach ($errors as $error) {
            $this->components->error($error);
        }

        return self::FAILURE;
    }
}
