<?php

namespace App\Notifications;

use App\Jobs\ProcessInboundEmail;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Number;
use Symfony\Component\Mime\Email;

/**
 * Tells a known user, at their registered address, that an emailed reply was not posted. It names no task, project or
 * content, because the reply may not have come from them.
 */
#[Tries(3)]
#[Backoff(30, 120)]
class InboundRejectedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $reason) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Only an active user's verified address is told.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $notifiable instanceof User && $notifiable->isActive() && $notifiable->hasVerifiedEmail();
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Your emailed reply was not posted'))
            ->markdown('mail.inbound-rejected', [
                'explanation' => $this->explanation(),
                'appUrl' => url('/'),
            ])
            ->withSymfonyMessage(function (Email $message): void {
                $message->getHeaders()->addTextHeader('Auto-Submitted', 'auto-replied');
                $message->getHeaders()->addTextHeader('X-Auto-Response-Suppress', 'OOF, AutoReply');
            });
    }

    private function explanation(): string
    {
        return match ($this->reason) {
            ProcessInboundEmail::REASON_SENDER_MISMATCH => __('It was sent from an address that does not match your account. Replies must come from the email address you sign in with.'),
            ProcessInboundEmail::REASON_ATTACHMENT_TOO_LARGE => __('One of its attachments was larger than :size. Upload large files in TeamPM instead.', ['size' => Number::fileSize(ProcessInboundEmail::maxAttachmentBytes())]),
            ProcessInboundEmail::REASON_TOO_MANY_ATTACHMENTS => __('It had more than :count attachments. Upload the files in TeamPM instead.', ['count' => ProcessInboundEmail::MAX_ATTACHMENTS]),
            default => __('You can no longer comment on that conversation by email.'),
        };
    }
}
