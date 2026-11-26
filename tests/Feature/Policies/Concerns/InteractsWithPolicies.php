<?php

namespace Tests\Feature\Policies\Concerns;

use App\Enums\UserType;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

trait InteractsWithPolicies
{
    /**
     * Inspect an ability and name its outcome: "allowed", "forbidden" (403) or "not found" (404).
     *
     * @param  mixed  $arguments  the record, or an array of the record or class name and extra arguments
     */
    protected function outcome(User $user, string $ability, mixed $arguments = []): string
    {
        $response = Gate::forUser($user)->inspect($ability, $arguments);

        if ($response->allowed()) {
            return 'allowed';
        }

        return $response->status() === 404 ? 'not found' : 'forbidden';
    }

    /**
     * Create a user of the given type, optionally as a member of the project. Clients belong to the project's company.
     */
    protected function userOfType(UserType $type, ?Project $memberOf = null): User
    {
        $factory = match ($type) {
            UserType::Admin => User::factory()->admin(),
            UserType::Client => User::factory()->client($memberOf?->company),
            UserType::Subcontractor => User::factory()->subcontractor(),
        };

        $user = $factory->create();

        if ($memberOf !== null) {
            $memberOf->members()->attach($user);
        }

        return $user;
    }
}
