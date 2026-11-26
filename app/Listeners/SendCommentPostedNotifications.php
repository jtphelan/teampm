<?php

namespace App\Listeners;

use App\Events\CommentPosted;
use App\Notifications\CommentPostedNotification;
use Illuminate\Support\Facades\Notification;

class SendCommentPostedNotifications
{
    /**
     * Email each user chosen in the comment's notify list who has not been emailed about it yet. Each recipient gets
     * their own queued message; RecordCommentEmailed stamps emailed_at once it is sent.
     */
    public function handle(CommentPosted $event): void
    {
        $comment = $event->comment->loadMissing('task');

        $recipients = $comment->recipients()
            ->wherePivotNull('emailed_at')
            ->whereNull('users.deactivated_at')
            ->orderBy('users.id')
            ->get();

        if ($recipients->isEmpty()) {
            return;
        }

        Notification::send($recipients, new CommentPostedNotification($comment));
    }
}
