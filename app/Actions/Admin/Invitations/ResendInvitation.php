<?php

namespace App\Actions\Admin\Invitations;

use App\Actions\Admin\Invitations\Concerns\SendsInvitations;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ResendInvitation
{
    use SendsInvitations;

    /**
     * Email a pending invitation again with a new link, valid for another seven days. The previous link stops working,
     * and the actor becomes the inviter whose account the invitation depends on.
     *
     * Authorized with InvitationPolicy::create, since resending issues a new invitation link.
     *
     * @throws AuthorizationException when the actor may not invite people
     * @throws ValidationException when the invitation was accepted or its address now has an account
     */
    public function handle(User $actor, Invitation $invitation): Invitation
    {
        Gate::forUser($actor)->authorize('create', Invitation::class);

        if ($invitation->isAccepted()) {
            throw ValidationException::withMessages(['invitation' => __('This invitation has already been accepted.')]);
        }

        if (User::query()->where('email', $invitation->email)->exists()) {
            throw ValidationException::withMessages(['invitation' => __('Someone with this email address already has an account.')]);
        }

        $plainToken = $this->issueToken($invitation);
        $invitation->forceFill(['invited_by_id' => $actor->getKey()])->save();

        $this->sendInvitation($invitation, $plainToken, $actor);

        return $invitation;
    }
}
