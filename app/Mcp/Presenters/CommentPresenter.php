<?php

namespace App\Mcp\Presenters;

use App\Models\Attachment;
use App\Models\Comment;
use App\Models\User;

/**
 * A comment for MCP tool output: its plain text (Comment::body_text), never its HTML. Callers load comments through
 * Comment::visibleTo, so only sides the viewer may see reach this presenter.
 */
class CommentPresenter
{
    public function __construct(private PersonPresenter $people) {}

    /**
     * The relations present() reads; eager-load them for lists.
     *
     * @return list<string>
     */
    public static function relations(): array
    {
        return ['author', 'attachments'];
    }

    /**
     * @return array<string, mixed>
     */
    public function present(Comment $comment, User $viewer): array
    {
        return [
            'id' => $comment->id,
            'side' => $comment->side->value,
            'author' => $this->people->present($comment->author, $viewer),
            'posted_at' => $this->people->moment($comment->created_at, $viewer),
            'edited_at' => $this->people->moment($comment->edited_at, $viewer),
            'source' => $comment->source->value,
            'transferred_from_comment_id' => $comment->transferred_from_id,
            'text' => $comment->body_text,
            'files' => $comment->attachments
                ->map(fn (Attachment $attachment): array => ['id' => $attachment->id, 'name' => $attachment->original_name])
                ->values()
                ->all(),
        ];
    }
}
