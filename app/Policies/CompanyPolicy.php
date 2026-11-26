<?php

namespace App\Policies;

use App\Models\Company;
use App\Models\User;
use App\Policies\Concerns\DeniesInactiveUsers;
use Illuminate\Auth\Access\Response;

/**
 * Companies are managed by admins only; the admin pages do not exist for anyone else.
 */
class CompanyPolicy
{
    use DeniesInactiveUsers;

    public function viewAny(User $user): Response
    {
        return $this->adminOnly($user);
    }

    public function view(User $user, Company $company): Response
    {
        return $this->adminOnly($user);
    }

    public function create(User $user): Response
    {
        return $this->adminOnly($user);
    }

    public function update(User $user, Company $company): Response
    {
        return $this->adminOnly($user);
    }

    private function adminOnly(User $user): Response
    {
        return $user->isAdmin() ? Response::allow() : Response::denyAsNotFound();
    }
}
