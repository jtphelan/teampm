<?php

namespace App\Actions\Admin\People;

use App\Actions\Projects\RemoveProjectMember;
use App\Concerns\ProfileValidationRules;
use App\Models\Company;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UpdateUser
{
    use ProfileValidationRules;

    public function __construct(private RemoveProjectMember $removeProjectMember) {}

    /**
     * Update a person's name and timezone, and the company of a client or subcontractor. A user's type never changes
     * after creation.
     *
     * Moving a client to another company removes them from every project of other companies (and unassigns them from
     * those projects' tasks), so a client is only ever a member of their own company's projects. A subcontractor's
     * company is optional and only tells admins which firm they work through: it changes no access.
     *
     * @param  array<string, mixed>  $input  name, timezone and, for clients and subcontractors, company_id
     *
     * @throws AuthorizationException when the actor may not manage people
     * @throws ValidationException when the input is invalid
     */
    public function handle(User $actor, User $user, array $input): User
    {
        Gate::forUser($actor)->authorize('update', $user);

        /** @var array{name: string, timezone: string, company_id?: int|string|null} $validated */
        $validated = Validator::make($input, [
            'name' => $this->nameRules(),
            'timezone' => ['required', 'string', 'timezone:all'],
            'company_id' => match (true) {
                $user->isClient() => ['required', 'integer', Rule::exists(Company::class, 'id')],
                $user->isSubcontractor() => ['nullable', 'integer', Rule::exists(Company::class, 'id')],
                default => ['exclude'],
            },
        ], [
            'company_id.required' => __('Choose the client’s company.'),
        ])->validate();

        $companyId = isset($validated['company_id']) ? (int) $validated['company_id'] : null;
        $changesCompany = array_key_exists('company_id', $validated) && $companyId !== $user->company_id;

        if ($changesCompany && $companyId !== null && Company::query()->whereKey($companyId)->whereNotNull('archived_at')->exists()) {
            throw ValidationException::withMessages([
                'company_id' => $user->isClient()
                    ? __('An archived company can’t take on new clients.')
                    : __('An archived company can’t take on new subcontractors.'),
            ]);
        }

        DB::transaction(function () use ($actor, $user, $validated, $companyId, $changesCompany): void {
            $user->fill([
                'name' => $validated['name'],
                'timezone' => $validated['timezone'],
            ]);

            if ($changesCompany) {
                $user->forceFill(['company_id' => $companyId]);
            }

            $user->save();

            if (! $changesCompany || ! $user->isClient()) {
                return;
            }

            $otherCompaniesProjects = $user->projects()->where('projects.company_id', '!=', $companyId)->get();

            foreach ($otherCompaniesProjects as $project) {
                $this->removeProjectMember->handle($project, $user, $actor);
            }
        });

        return $user;
    }
}
