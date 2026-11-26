<?php

namespace App\Listeners;

use App\Models\User;
use App\Notifications\CommentPostedNotification;
use Illuminate\Notifications\Events\NotificationSent;

class RecordCommentEmailed
{
    /**
     * Stamp the recipient's comment_recipients row once their comment email has actually been sent.
     */
    public function handle(NotificationSent $event): void
    {
        if ($event->channel !== 'mail'
            || ! $event->notification instanceof CommentPostedNotification
            || ! $event->notifiable instanceof User) {
            return;
        }

        $event->notification->comment->recipients()->updateExistingPivot($event->notifiable->getKey(), [
            'emailed_at' => now(),
        ]);
    }
}
