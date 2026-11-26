<?php

namespace App\Actions\Admin\Companies;

use App\Models\Company;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

class UnarchiveCompany
{
    /**
     * Restore an archived client company. Restoring an active company changes nothing.
     *
     * @throws AuthorizationException when the actor may not manage companies
     */
    public function handle(User $actor, Company $company): void
    {
        Gate::forUser($actor)->authorize('update', $company);

        if (! $company->isArchived()) {
            return;
        }

        $company->forceFill(['archived_at' => null])->save();
    }
}
