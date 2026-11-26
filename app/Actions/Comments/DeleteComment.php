<?php

namespace App\Actions\Comments;

use App\Actions\Attachments\DeleteAttachment;
use App\Models\Comment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DeleteComment
{
    public function __construct(private DeleteAttachment $deleteAttachment) {}

    /**
     * Move a comment to the trash and delete its files for good.
     *
     * @throws AuthorizationException when the user may not delete the comment or one of its files
     */
    public function handle(User $actor, Comment $comment): void
    {
        Gate::forUser($actor)->authorize('delete', $comment);

        DB::transaction(function () use ($actor, $comment): void {
            foreach ($comment->attachments()->get() as $attachment) {
                $this->deleteAttachment->handle($actor, $attachment);
            }

            $comment->delete();
        });
    }
}
