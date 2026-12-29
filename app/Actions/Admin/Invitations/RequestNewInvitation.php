<?php

namespace App\Actions\Admin\Invitations;

use App\Enums\UserType;
use App\Models\Invitation;
use App\Models\User;
use App\Notifications\NewInvitationRequestedNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

class RequestNewInvitation
{
    /**
     * How long before admins are emailed about the same invitation again.
     */
    private const int SECONDS_BETWEEN_EMAILS = 86400;

    /**
     * Ask an admin to resend an invitation that no longer works, for an invited person without an account who opened its
     * link or used "Forgot password". The inviter is emailed, or every active admin when the inviter can no longer help.
     *
     * Returns what to tell the visitor, or null when the address has no such invitation. Repeated requests get the same
     * answer, but admins are emailed at most once a day per invitation, whichever way the person tried.
     */
    public function handle(string $email): ?string
    {
        $invitation = Invitation::query()->with('invitedBy')->openFor($email)->first();

        if ($invitation === null || $invitation->isUsable()) {
            return null;
        }

        RateLimiter::attempt(
            'new-invitation-request:'.$invitation->getKey(),
            1,
            fn () => $this->notifyAdmins($invitation),
            self::SECONDS_BETWEEN_EMAILS,
        );

        return $invitation->isExpired()
            ? __('This invitation has expired. We’ve sent a message to the admin to send you a new invite link.')
            : __('This invitation is no longer valid. We’ve sent a message to the admin to send you a new invite link.');
    }

    private function notifyAdmins(Invitation $invitation): void
    {
        $inviter = $invitation->invitedBy;

        $admins = $inviter->isAdmin() && $inviter->isActive()
            ? $inviter
            : User::query()->where('type', UserType::Admin)->whereNull('deactivated_at')->get();

        Notification::send($admins, new NewInvitationRequestedNotification($invitation));
    }
}
