<?php

namespace App\Actions\Admin\Invitations;

use App\Actions\Admin\Invitations\Concerns\SendsInvitations;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InviteUser
{
    use SendsInvitations;

    /**
     * Invite a person by email. The invitation expires after seven days, and accepting it creates the account with the
     * given type, company and project memberships. Inviting an address again replaces its pending invitation.
     *
     * Clients need an active company and may only join that company's projects. A subcontractor's company is optional
     * and changes no access (it tells admins which firm they work through), so they may join any project. Admins have
     * neither a company nor memberships (they see every project), so those are dropped.
     *
     * @param  array<int, int|string>  $projectIds
     *
     * @throws AuthorizationException when the actor may not invite people
     * @throws ValidationException when the email, company or projects are invalid
     */
    public function handle(User $actor, string $email, UserType $type, ?Company $company, array $projectIds): Invitation
    {
        Gate::forUser($actor)->authorize('create', Invitation::class);

        $email = Str::lower(trim($email));
        $company = $type === UserType::Admin ? null : $company;
        $projectIds = $type === UserType::Admin ? [] : array_values(array_unique(array_map(intval(...), $projectIds)));

        Validator::make(['email' => $email, 'company' => $company?->getKey()], [
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class, 'email')],
            'company' => $type === UserType::Client ? ['required'] : [],
        ], [
            'email.unique' => __('Someone with this email address already has an account.'),
            'company.required' => __('Choose the client’s company.'),
        ])->validate();

        if ($company?->isArchived()) {
            throw ValidationException::withMessages(['company' => $type === UserType::Client
                ? __('An archived company can’t take on new clients.')
                : __('An archived company can’t take on new subcontractors.')]);
        }

        $this->ensureProjectsAreJoinable($projectIds, $type === UserType::Client ? $company : null);

        $invitation = new Invitation([
            'email' => $email,
            'type' => $type,
            'company_id' => $company?->getKey(),
            'project_ids' => $projectIds,
        ]);
        $invitation->forceFill(['invited_by_id' => $actor->getKey()]);
        $plainToken = $this->issueToken($invitation);

        DB::transaction(function () use ($invitation): void {
            Invitation::query()->where('email', $invitation->email)->whereNull('accepted_at')->delete();

            $invitation->save();
        });

        $this->sendInvitation($invitation, $plainToken, $actor);

        return $invitation;
    }

    /**
     * @param  list<int>  $projectIds
     *
     * @throws ValidationException when a project is missing or archived, or belongs to another company than a client's
     */
    private function ensureProjectsAreJoinable(array $projectIds, ?Company $clientCompany): void
    {
        if ($projectIds === []) {
            return;
        }

        $projects = Project::query()->whereKey($projectIds)->get(['id', 'company_id', 'archived_at']);

        $message = match (true) {
            $projects->count() !== count($projectIds) => __('Choose existing projects.'),
            $projects->contains(fn (Project $project): bool => $project->isArchived()) => __('Choose active projects.'),
            $clientCompany !== null && $projects->contains(fn (Project $project): bool => $project->company_id !== $clientCompany->id) => __('A client can only join projects of their own company.'),
            default => null,
        };

        if ($message !== null) {
            throw ValidationException::withMessages(['projects' => $message]);
        }
    }
}
