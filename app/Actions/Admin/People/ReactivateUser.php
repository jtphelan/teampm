<?php

namespace App\Actions\Admin\People;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

class ReactivateUser
{
    /**
     * Let a deactivated person sign in again. Their project memberships were kept, so they regain the same access.
     * Reactivating an active user changes nothing.
     *
     * Authorized with UserPolicy::deactivate, the ability that governs a user's active state.
     *
     * @throws AuthorizationException when the actor may not change the user's active state
     */
    public function handle(User $actor, User $user): void
    {
        Gate::forUser($actor)->authorize('deactivate', $user);

        if ($user->isActive()) {
            return;
        }

        $user->forceFill(['deactivated_at' => null])->save();
    }
}
