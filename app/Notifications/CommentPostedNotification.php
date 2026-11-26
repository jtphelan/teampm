<?php

namespace App\Notifications;

use App\Enums\Side;
use App\Models\Comment;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Gate;

/**
 * A comment the recipient was chosen to be notified about. The mail shows only that comment, on its own side.
 */
class CommentPostedNotification extends TaskMailNotification
{
    /**
     * The most attachment names listed in the mail.
     */
    public const int ATTACHMENT_NAME_LIMIT = 5;

    public function __construct(public Comment $comment)
    {
        parent::__construct($comment->task, $comment->side);
    }

    /**
     * Also re-check that the comment itself still exists and is visible to the recipient.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return parent::shouldSend($notifiable, $channel)
            && Gate::forUser($notifiable)->allows('view', $this->comment);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $recipient = $this->recipient($notifiable);

        $attachmentNames = $this->comment->attachments()
            ->orderBy('id')
            ->limit(self::ATTACHMENT_NAME_LIMIT)
            ->pluck('original_name')
            ->all();
        $attachmentCount = $this->comment->attachments()->count();

        return $this->taskMail($recipient)->markdown(match ($this->side) {
            Side::Client => 'mail.comment-posted.client',
            Side::Subcontractor => 'mail.comment-posted.subcontractor',
        }, [
            ...$this->taskData($recipient),
            'authorName' => $this->displayName($this->comment->author, $recipient),
            'bodyHtml' => $this->mailHtml($this->comment->body),
            'attachmentNames' => $attachmentNames,
            'moreAttachmentCount' => max(0, $attachmentCount - count($attachmentNames)),
        ]);
    }
}
