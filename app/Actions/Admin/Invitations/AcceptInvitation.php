<?php

namespace App\Actions\Admin\Invitations;

use App\Actions\Projects\AddProjectMember;
use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AcceptInvitation
{
    use PasswordValidationRules, ProfileValidationRules;

    public function __construct(private AddProjectMember $addProjectMember) {}

    /**
     * Find the invitation a plain token belongs to, whatever its state.
     */
    public function find(string $plainToken): ?Invitation
    {
        return Invitation::query()
            ->with('invitedBy')
            ->where('token_hash', hash('sha256', $plainToken))
            ->first();
    }

    /**
     * Explain why the invitation can't be accepted, or return null when it can.
     */
    public function refusal(?Invitation $invitation): ?string
    {
        if ($invitation === null) {
            return __('This invitation link isn’t valid. Check that you copied the whole link from the email.');
        }

        if ($invitation->isAccepted()) {
            return __('This invitation has already been accepted. Log in to continue.');
        }

        if ($invitation->isExpired()) {
            return __('This invitation has expired. Ask the person who invited you to send a new one.');
        }

        if (! $invitation->invitedBy->isActive()) {
            return __('This invitation is no longer valid. Ask the team to send you a new one.');
        }

        if (User::query()->where('email', $invitation->email)->exists()) {
            return __('An account already exists for this email address. Log in to continue.');
        }

        return null;
    }

    /**
     * Create the invited person's account with a verified email address, add the invited project memberships (as the
     * inviting admin), and mark the invitation accepted. Projects that were deleted, or that no longer belong to a
     * client's company, are skipped.
     *
     * @param  array<string, mixed>  $input  name, password and password_confirmation
     *
     * @throws ValidationException when the input is invalid or the invitation can't be accepted (key "invitation")
     */
    public function handle(string $plainToken, array $input): User
    {
        /** @var array{name: string, password: string} $validated */
        $validated = Validator::make($input, [
            'name' => $this->nameRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        return DB::transaction(function () use ($plainToken, $validated): User {
            $invitation = Invitation::query()
                ->with('invitedBy')
                ->where('token_hash', hash('sha256', $plainToken))
                ->lockForUpdate()
                ->first();

            $refusal = $this->refusal($invitation);

            if ($invitation === null || $refusal !== null) {
                throw ValidationException::withMessages(['invitation' => $refusal]);
            }

            $user = new User;
            $user->forceFill([
                'name' => $validated['name'],
                'email' => $invitation->email,
                'password' => $validated['password'],
                'type' => $invitation->type,
                'company_id' => $invitation->company_id,
                'email_verified_at' => now(),
            ])->save();

            $projects = Project::query()
                ->whereKey($invitation->project_ids)
                ->when($user->isClient(), fn ($query) => $query->where('company_id', $user->company_id))
                ->get();

            foreach ($projects as $project) {
                $this->addProjectMember->handle($project, $user, $invitation->invitedBy);
            }

            $invitation->forceFill(['accepted_at' => now()])->save();

            return $user;
        });
    }
}
