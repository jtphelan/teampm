<?php

namespace App\Policies;

use App\Models\User;
use App\Policies\Concerns\DeniesInactiveUsers;
use Illuminate\Auth\Access\Response;

/**
 * People are managed by admins only; the admin pages do not exist for anyone else. Anyone may see the profile (photo,
 * contact details) of a person they may see unmasked (User::canSee).
 */
class UserPolicy
{
    use DeniesInactiveUsers;

    public function viewAny(User $user): Response
    {
        return $this->adminOnly($user);
    }

    public function view(User $user, User $model): Response
    {
        return $this->adminOnly($user);
    }

    /**
     * Whether the user may see the other person's profile photo and contact details.
     */
    public function viewProfile(User $user, User $model): Response
    {
        return $user->canSee($model) ? Response::allow() : Response::denyAsNotFound();
    }

    public function create(User $user): Response
    {
        return $this->adminOnly($user);
    }

    public function update(User $user, User $model): Response
    {
        return $this->adminOnly($user);
    }

    /**
     * Admins may deactivate anyone but themselves, so the last admin cannot lock everyone out by accident.
     */
    public function deactivate(User $user, User $model): Response
    {
        $adminOnly = $this->adminOnly($user);

        if ($adminOnly->denied()) {
            return $adminOnly;
        }

        return $user->is($model) ? Response::deny('You cannot deactivate yourself.') : Response::allow();
    }

    private function adminOnly(User $user): Response
    {
        return $user->isAdmin() ? Response::allow() : Response::denyAsNotFound();
    }
}
