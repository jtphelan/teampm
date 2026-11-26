<?php

namespace App\Actions\Projects;

use App\Enums\UserType;
use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CreateProject
{
    /**
     * Create a project for an active company. The owner, when given, must be an active admin. Other fields are
     * ignored.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException when the actor may not create projects (admins only)
     * @throws ValidationException when the input is invalid
     */
    public function handle(User $actor, array $data): Project
    {
        Gate::forUser($actor)->authorize('create', Project::class);

        $validated = Validator::make($data, [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'company_id' => ['required', 'integer', Rule::exists('companies', 'id')->whereNull('archived_at')],
            'owner_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('type', UserType::Admin->value)->whereNull('deactivated_at'),
            ],
        ], [
            'company_id.exists' => __('Choose an active company.'),
            'owner_id.exists' => __('The owner must be an active admin.'),
        ])->validate();

        return Project::query()->create([
            'name' => trim((string) $validated['name']),
            'description' => $this->normalizeDescription($validated['description'] ?? null),
            'company_id' => (int) $validated['company_id'],
            'owner_id' => filled($validated['owner_id'] ?? null) ? (int) $validated['owner_id'] : null,
        ]);
    }

    private function normalizeDescription(mixed $description): ?string
    {
        return is_string($description) && trim($description) !== '' ? trim($description) : null;
    }
}
