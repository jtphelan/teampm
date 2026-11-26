<?php

namespace App\Notifications;

use App\Models\Invitation;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Symfony\Component\Mime\Email;

/**
 * The invitation email, sent on demand to the invited address. It carries the plain token (only its hash is stored)
 * and never mentions projects or anything else inside the app.
 */
class InvitationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public readonly int $invitationId;

    public readonly string $inviterName;

    public readonly CarbonInterface $expiresAt;

    public function __construct(Invitation $invitation, public readonly string $token, User $inviter)
    {
        $this->invitationId = $invitation->id;
        $this->inviterName = $inviter->name;
        $this->expiresAt = $invitation->expires_at;

        $this->afterCommit();
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Send only while this token is still the invitation's current one: a revoked, resent or accepted invitation's
     * queued email is dropped.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return Invitation::query()
            ->whereKey($this->invitationId)
            ->where('token_hash', hash('sha256', $this->token))
            ->whereNull('accepted_at')
            ->exists();
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $appName = config('app.name');

        return (new MailMessage)
            ->subject(__("You're invited to :app", ['app' => $appName]))
            ->greeting(__('Hello!'))
            ->line(__(':inviter has invited you to join :app.', ['inviter' => $this->inviterName, 'app' => $appName]))
            ->action(__('Accept invitation'), route('invitations.accept', $this->token))
            ->line(__('This invitation expires on :date.', ['date' => $this->expiresAt->format('M j, Y')]))
            ->line(__('If you weren’t expecting this invitation, you can ignore this email.'))
            ->withSymfonyMessage(function (Email $message): void {
                $message->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');
            });
    }
}
