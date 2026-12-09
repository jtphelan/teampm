<?php

namespace Database\Factories;

use App\Enums\UserType;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'type' => UserType::Client,
            'company_id' => Company::factory(),
            'timezone' => 'America/Chicago',
            'deactivated_at' => null,
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ];
    }

    /**
     * Indicate that the user is an admin, who belongs to no company.
     */
    public function admin(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => UserType::Admin,
            'company_id' => null,
        ]);
    }

    /**
     * Indicate that the user is a client of the given company, or of a new company.
     */
    public function client(?Company $company = null): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => UserType::Client,
            'company_id' => $company ?? Company::factory(),
        ]);
    }

    /**
     * Indicate that the user is a subcontractor, working through the given company or through none.
     */
    public function subcontractor(?Company $company = null): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => UserType::Subcontractor,
            'company_id' => $company?->id,
        ]);
    }

    /**
     * Indicate that the user has been deactivated.
     */
    public function deactivated(): static
    {
        return $this->state(fn (array $attributes) => [
            'deactivated_at' => now(),
        ]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Indicate that the user has no password, like an account created from a public task submission.
     */
    public function passwordless(): static
    {
        return $this->state(fn (array $attributes) => [
            'password' => null,
        ]);
    }

    /**
     * Indicate that the model has two-factor authentication configured.
     */
    public function withTwoFactor(): static
    {
        return $this->state(fn (array $attributes) => [
            'two_factor_secret' => encrypt('secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
            'two_factor_confirmed_at' => now(),
        ]);
    }
}
