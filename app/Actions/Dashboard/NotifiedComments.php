<?php

namespace App\Actions\Dashboard;

use App\Models\Comment;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * The comments the viewer was chosen to be notified about (comment_recipients), like the notification bell: only
 * comments still visible to the viewer (Comment::visibleTo) are listed.
 */
class NotifiedComments
{
    /**
     * The latest notified comments, newest notification first, each with its comment_recipients row id
     * (notification_id) and read time (notification_read_at), and its author and task (with the task's project).
     *
     * @return Collection<int, Comment>
     */
    public function latest(User $viewer, int $limit): Collection
    {
        return Comment::query()
            ->visibleTo($viewer)
            ->join('comment_recipients', 'comment_recipients.comment_id', '=', 'comments.id')
            ->where('comment_recipients.user_id', $viewer->getKey())
            ->select('comments.*', 'comment_recipients.id as notification_id', 'comment_recipients.read_at as notification_read_at')
            ->with(['author', 'task.project'])
            ->orderByDesc('comment_recipients.created_at')
            ->orderByDesc('comment_recipients.id')
            ->limit($limit)
            ->get();
    }
}
