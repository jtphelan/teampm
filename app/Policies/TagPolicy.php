<?php

namespace App\Policies;

use App\Models\Tag;
use App\Models\User;
use App\Policies\Concerns\DeniesInactiveUsers;
use Illuminate\Auth\Access\Response;

/**
 * Everyone sees the global tag list; only admins manage it, and the management pages do not exist for anyone else.
 */
class TagPolicy
{
    use DeniesInactiveUsers;

    public function viewAny(User $user): bool
    {
        return true;
    }

    public function create(User $user): Response
    {
        return $this->adminOnly($user);
    }

    public function update(User $user, Tag $tag): Response
    {
        return $this->adminOnly($user);
    }

    public function delete(User $user, Tag $tag): Response
    {
        return $this->adminOnly($user);
    }

    private function adminOnly(User $user): Response
    {
        return $user->isAdmin() ? Response::allow() : Response::denyAsNotFound();
    }
}
