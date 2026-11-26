<?php

namespace App\Actions\Projects;

use App\Enums\UserType;
use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UpdateProject
{
    /**
     * Change a project's name, description, company or owner; fields left out keep their value and other fields are
     * ignored. A new company must be active, and a project can't move to another company while it has client members
     * from a different one. A new owner must be an active admin.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException when the actor may not view (404) or update (403) the project
     * @throws ValidationException when the input is invalid
     */
    public function handle(Project $project, array $data, User $actor): Project
    {
        Gate::forUser($actor)->authorize('update', $project);

        $data = Arr::only($data, ['name', 'description', 'company_id', 'owner_id']);

        $validated = Validator::make($data, [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'company_id' => [
                'sometimes',
                'required',
                'integer',
                Rule::exists('companies', 'id')->where(fn (Builder $query) => $query
                    ->whereNull('archived_at')
                    ->orWhere('id', $project->company_id)),
            ],
            'owner_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where(fn (Builder $query) => $query
                    ->where(fn (Builder $admins) => $admins->where('type', UserType::Admin->value)->whereNull('deactivated_at'))
                    ->orWhere('id', $project->owner_id)),
            ],
        ], [
            'company_id.exists' => __('Choose an active company.'),
            'owner_id.exists' => __('The owner must be an active admin.'),
        ])->validate();

        if (array_key_exists('name', $validated)) {
            $project->name = trim((string) $validated['name']);
        }

        if (array_key_exists('description', $validated)) {
            $description = $validated['description'];
            $project->description = is_string($description) && trim($description) !== '' ? trim($description) : null;
        }

        if (array_key_exists('owner_id', $validated)) {
            $project->owner_id = filled($validated['owner_id']) ? (int) $validated['owner_id'] : null;
        }

        if (array_key_exists('company_id', $validated)) {
            $this->ensureClientMembersBelongTo($project, (int) $validated['company_id']);

            $project->company_id = (int) $validated['company_id'];
        }

        $project->save();

        return $project;
    }

    /**
     * A client member must belong to the project's company, so the company can only change once they are removed.
     *
     * @throws ValidationException when a client member belongs to another company
     */
    private function ensureClientMembersBelongTo(Project $project, int $companyId): void
    {
        if ($companyId === $project->company_id) {
            return;
        }

        $hasClientsFromAnotherCompany = $project->members()
            ->where('users.type', UserType::Client->value)
            ->where(fn ($query) => $query->whereNull('users.company_id')->orWhere('users.company_id', '!=', $companyId))
            ->exists();

        if ($hasClientsFromAnotherCompany) {
            throw ValidationException::withMessages([
                'company_id' => __('Remove the project’s client members before moving it to another company.'),
            ]);
        }
    }
}
