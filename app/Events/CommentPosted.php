<?php

namespace App\Events;

use App\Models\Comment;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A comment was posted on one side of a task. Dispatched once the posting transaction commits.
 */
class CommentPosted implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public Comment $comment,
    ) {}
}
