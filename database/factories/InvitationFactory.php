<?php

namespace Database\Factories;

use App\Enums\UserType;
use App\Models\Company;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Invitation>
 */
class InvitationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'email' => fake()->unique()->safeEmail(),
            'type' => UserType::Client,
            'company_id' => Company::factory(),
            'project_ids' => [],
            'token_hash' => hash('sha256', Str::random(40)),
            'invited_by_id' => User::factory()->admin(),
            'expires_at' => now()->addDays(7),
            'accepted_at' => null,
        ];
    }

    /**
     * Indicate that the invitation is for a subcontractor, with no company unless one is given.
     */
    public function subcontractor(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => UserType::Subcontractor,
            'company_id' => null,
        ]);
    }

    /**
     * Indicate that the invitation has been accepted.
     */
    public function accepted(): static
    {
        return $this->state(fn (array $attributes) => [
            'accepted_at' => now(),
        ]);
    }

    /**
     * Indicate that the invitation has expired.
     */
    public function expired(): static
    {
        return $this->state(fn (array $attributes) => [
            'expires_at' => now()->subDay(),
        ]);
    }
}
