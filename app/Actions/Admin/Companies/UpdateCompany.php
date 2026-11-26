<?php

namespace App\Actions\Admin\Companies;

use App\Models\Company;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class UpdateCompany
{
    /**
     * Rename a client company.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws AuthorizationException when the actor may not manage companies
     * @throws ValidationException when the name is missing or too long
     */
    public function handle(User $actor, Company $company, array $input): Company
    {
        Gate::forUser($actor)->authorize('update', $company);

        /** @var array{name: string} $validated */
        $validated = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
        ])->validate();

        $company->update(['name' => $validated['name']]);

        return $company;
    }
}
