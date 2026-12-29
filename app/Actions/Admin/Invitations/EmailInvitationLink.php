<?php

namespace App\Actions\Admin\Invitations;

use App\Actions\Admin\Invitations\Concerns\SendsInvitations;
use App\Models\Invitation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class EmailInvitationLink
{
    use SendsInvitations;

    /**
     * How long the same invitation waits before it can be asked for again, like the password broker's throttle.
     */
    private const int SECONDS_BETWEEN_LINKS = 60;

    /**
     * Email a new link to an invited person who used "Forgot password" before they had an account. The previous link
     * stops working and the expiry date stays, so nobody can extend their own invitation.
     *
     * Does nothing for any other address. The caller must not tell the visitor whether a link was sent.
     */
    public function handle(string $email): void
    {
        DB::transaction(function () use ($email): void {
            $invitation = Invitation::query()->with('invitedBy')->openFor($email)->lockForUpdate()->first();

            if ($invitation === null || ! $invitation->isUsable()) {
                return;
            }

            if (! RateLimiter::attempt('invitation-link:'.$invitation->getKey(), 1, fn (): bool => true, self::SECONDS_BETWEEN_LINKS)) {
                return;
            }

            $expiresAt = $invitation->expires_at;
            $plainToken = $this->issueToken($invitation);
            $invitation->forceFill(['expires_at' => $expiresAt])->save();

            $this->sendInvitation($invitation, $plainToken, $invitation->invitedBy);
        });
    }
}
