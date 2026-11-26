<?php

namespace App\Policies\Concerns;

use App\Models\User;
use Illuminate\Auth\Access\Response;

trait DeniesInactiveUsers
{
    /**
     * Deny every ability to deactivated users. This never grants an ability.
     */
    public function before(User $user, string $ability): ?Response
    {
        return $user->isActive() ? null : Response::denyAsNotFound();
    }
}
