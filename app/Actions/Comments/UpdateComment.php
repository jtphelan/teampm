<?php

namespace App\Actions\Comments;

use App\Actions\SanitizeHtml;
use App\Models\Comment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class UpdateComment
{
    public function __construct(private SanitizeHtml $sanitizeHtml) {}

    /**
     * Change the body of the user's own comment, marking it edited when the body changes.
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

        $comment->fill(['body' => $body, 'body_text' => $bodyText]);
        $comment->forceFill(['edited_at' => now()]);
        $comment->save();

        return $comment;
    }
}
