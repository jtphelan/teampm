<?php

namespace App\Actions\Comments;

use App\Actions\SanitizeHtml;
use App\Models\Comment;
use App\Models\User;
use App\Notifications\CommentPostedNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

class UpdateComment
{
    public function __construct(private SanitizeHtml $sanitizeHtml, private MentionableUsers $mentionableUsers) {}

    /**
     * Change the body of the user's own comment, marking it edited when the body changes. People the new body
     *
     * @mentions who weren't notified about the comment yet are added to its notified people and emailed once.
     *
     * @throws AuthorizationException when the user may not edit the comment
     * @throws ValidationException when the new body is empty and the comment has no files
     */
    public function handle(User $actor, Comment $comment, string $html): Comment
    {
        Gate::forUser($actor)->authorize('update', $comment);

        $body = $this->sanitizeHtml->handle($html);
        $bodyText = $this->sanitizeHtml->toPlainText($body);

        if ($bodyText === '' && ! $comment->attachments()->exists()) {
            throw ValidationException::withMessages(['body' => __('Write a comment or attach a file.')]);
        }

        if ($body === $comment->body) {
            return $comment;
        }

        $comment->loadMissing('task');

        $mentioned = $this->mentionableUsers->in($bodyText, $comment->task, $comment->side, $actor);
        $alreadyNotifiedIds = $mentioned->isEmpty() ? [] : $comment->recipients()->pluck('users.id')->map(intval(...))->all();
        $newlyMentioned = $mentioned->reject(fn (User $user): bool => in_array($user->id, $alreadyNotifiedIds, true))->values();

        DB::transaction(function () use ($comment, $body, $bodyText, $newlyMentioned): void {
            $comment->fill(['body' => $body, 'body_text' => $bodyText]);
            $comment->forceFill(['edited_at' => now()]);
            $comment->save();

            $comment->recipients()->attach($newlyMentioned->modelKeys());
        });

        // Sent straight to the new people only: re-announcing the comment would email anyone whose first email is
        // still queued a second time.
        if ($newlyMentioned->isNotEmpty()) {
            Notification::send($newlyMentioned, new CommentPostedNotification($comment));
        }

        return $comment;
    }
}
