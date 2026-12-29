<?php

namespace App\Notifications;

use App\Models\Invitation;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Symfony\Component\Mime\Email;

/**
 * Tells an admin that an invited person tried to get in but their invitation no longer works, so it needs resending.
 */
class NewInvitationRequestedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public readonly int $invitationId;

    public function __construct(Invitation $invitation)
    {
        $this->invitationId = $invitation->id;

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
     * Send only to an active admin, and only while the invitation still needs resending.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        $invitation = $this->invitation();

        return $notifiable instanceof User
            && $notifiable->isAdmin()
            && $notifiable->isActive()
            && $invitation !== null
            && ! $invitation->isAccepted()
            && ! $invitation->isUsable();
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $invitation = $this->invitation();
        $email = $invitation->email ?? '';
        $problem = $invitation?->isExpired()
            ? __(':email is trying to accept their invitation to :app, but it has expired. Please send them a new one.', ['email' => $email, 'app' => config('app.name')])
            : __(':email is trying to accept their invitation to :app, but it no longer works. Please send them a new one.', ['email' => $email, 'app' => config('app.name')]);

        return (new MailMessage)
            ->subject(__(':email needs a new invitation', ['email' => $email]))
            ->greeting(__('Hello!'))
            ->line($problem)
            ->action(__('Resend the invitation'), route('admin.people.index', ['tab' => 'invitations']))
            ->line(__('Find them under Pending invitations and choose Resend.'))
            ->withSymfonyMessage(function (Email $message): void {
                $message->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');
            });
    }

    private function invitation(): ?Invitation
    {
        return Invitation::query()->with('invitedBy')->find($this->invitationId);
    }
}
