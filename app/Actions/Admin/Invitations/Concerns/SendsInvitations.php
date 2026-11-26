<?php

namespace App\Actions\Admin\Invitations\Concerns;

use App\Models\Invitation;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

trait SendsInvitations
{
    /**
     * How long an invitation link stays valid.
     */
    protected const int VALID_FOR_DAYS = 7;

    /**
     * Give the invitation a fresh token and expiry (unsaved), and return the plain token. Only its SHA-256 hash is
     * stored, so the plain token exists only in the emailed link.
     */
    protected function issueToken(Invitation $invitation): string
    {
        $plainToken = Str::random(64);

        $invitation->forceFill([
            'token_hash' => hash('sha256', $plainToken),
            'expires_at' => now()->addDays(self::VALID_FOR_DAYS),
        ]);

        return $plainToken;
    }

    /**
     * Email the invitation link to the invited address.
     */
    protected function sendInvitation(Invitation $invitation, string $plainToken, User $inviter): void
    {
        Notification::route('mail', $invitation->email)
            ->notify(new InvitationNotification($invitation, $plainToken, $inviter));
    }
}
