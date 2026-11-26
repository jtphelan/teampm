<?php

namespace App\Policies;

use App\Models\Invitation;
use App\Models\User;
use App\Policies\Concerns\DeniesInactiveUsers;
use Illuminate\Auth\Access\Response;

/**
 * Invitations are managed by admins only; the admin pages do not exist for anyone else.
 */
class InvitationPolicy
{
    use DeniesInactiveUsers;

    public function viewAny(User $user): Response
    {
        return $this->adminOnly($user);
    }

    public function create(User $user): Response
    {
        return $this->adminOnly($user);
    }

    public function delete(User $user, Invitation $invitation): Response
    {
        return $this->adminOnly($user);
    }

    private function adminOnly(User $user): Response
    {
        return $user->isAdmin() ? Response::allow() : Response::denyAsNotFound();
    }
}
