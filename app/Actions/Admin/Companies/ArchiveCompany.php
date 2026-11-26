<?php

namespace App\Actions\Admin\Companies;

use App\Models\Company;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

class ArchiveCompany
{
    /**
     * Archive a client company, so it is no longer offered for new clients. Its people and projects are kept as they
     * are. Archiving an archived company changes nothing.
     *
     * @throws AuthorizationException when the actor may not manage companies
     */
    public function handle(User $actor, Company $company): void
    {
        Gate::forUser($actor)->authorize('update', $company);

        if ($company->isArchived()) {
            return;
        }

        $company->forceFill(['archived_at' => now()])->save();
    }
}
