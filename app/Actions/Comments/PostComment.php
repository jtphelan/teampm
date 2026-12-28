<?php

namespace App\Actions\Comments;

use App\Actions\Activity\RecordActivity;
use App\Actions\Attachments\CopyAttachment;
use App\Actions\Attachments\StoreAttachment;
use App\Actions\SanitizeHtml;
use App\Enums\AttachmentAudience;
use App\Enums\CommentSource;
use App\Enums\Side;
use App\Events\CommentPosted;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\InboundEmail;
use App\Models\Task;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class PostComment
{
    /**
     * The most comments one author may post from the web in WEB_RATE_LIMIT_SECONDS. Emailed replies have their own
     * limit in ProcessInboundEmail.
     */
    public const int WEB_COMMENTS_PER_WINDOW = 30;

    public const int WEB_RATE_LIMIT_SECONDS = 300;

    public function __construct(
        private SanitizeHtml $sanitizeHtml,
        private NotifiableUsers $notifiableUsers,
        private MentionableUsers $mentionableUsers,
        private StoreAttachment $storeAttachment,
        private CopyAttachment $copyAttachment,
        private RecordActivity $recordActivity,
    ) {}

    /**
     * Post a comment on one side of a task, with its notified users and files. Transferring a comment (admins only)
     * posts it on the other side of the same task and copies only the chosen files from the source comment.
     *
     * Everyone the comment @mentions (MentionableUsers) is notified too, whether or not they were in the notify list.
     *
     * Email replies arrive as escaped text wrapped in HTML by the caller; they are sanitized like editor HTML.
     *
     * @param  array<int, int|string>  $notifyUserIds  users to notify; each must be able to see the side
     * @param  array<int, UploadedFile|array{name: string, contents: string}>  $files
     * @param  array<int, int|string>  $copyAttachmentIds  files of the transferred comment to copy across
     *
     * @throws AuthorizationException when the author may not comment on the side, or transfer the comment (404)
     * @throws ValidationException when the comment is empty, the transfer target is wrong, a notified user can't see
     *                             the side, or the author has posted too many comments from the web recently
     */
    public function handle(
        User $author,
        Task $task,
        Side $side,
        string $html,
        array $notifyUserIds = [],
        array $files = [],
        CommentSource $source = CommentSource::Web,
        ?InboundEmail $inboundEmail = null,
        ?Comment $transferredFrom = null,
        array $copyAttachmentIds = [],
    ): Comment {
        $gate = Gate::forUser($author);
        $gate->authorize('create', [Comment::class, $task, $side]);

        $attachmentsToCopy = $this->attachmentsToCopy($author, $task, $side, $transferredFrom, $copyAttachmentIds);

        $body = $this->sanitizeHtml->handle($html);
        $bodyText = $this->sanitizeHtml->toPlainText($body);

        if ($bodyText === '' && $files === [] && $attachmentsToCopy->isEmpty()) {
            throw ValidationException::withMessages(['body' => __('Write a comment or attach a file.')]);
        }

        $recipientIds = array_values(array_unique([
            ...$this->recipientIds($task, $side, $author, $notifyUserIds),
            ...$this->mentionableUsers->in($bodyText, $task, $side, $author)->modelKeys(),
        ]));

        $rateLimitKey = 'web-comments:'.$author->getKey();

        if ($source === CommentSource::Web && RateLimiter::tooManyAttempts($rateLimitKey, self::WEB_COMMENTS_PER_WINDOW)) {
            throw ValidationException::withMessages(['body' => __('You’re posting comments very quickly. Wait a few minutes, then try again.')]);
        }

        $comment = DB::transaction(function () use (
            $author, $task, $side, $body, $bodyText, $source, $inboundEmail, $transferredFrom, $recipientIds, $files, $attachmentsToCopy,
        ): Comment {
            $comment = new Comment(['body' => $body, 'body_text' => $bodyText]);
            $comment->forceFill([
                'task_id' => $task->getKey(),
                'author_id' => $author->getKey(),
                'side' => $side,
                'source' => $source,
                'inbound_email_id' => $inboundEmail?->getKey(),
                'transferred_from_id' => $transferredFrom?->getKey(),
            ]);
            $comment->save();

            $comment->recipients()->attach($recipientIds);

            $audience = AttachmentAudience::forSide($side);

            foreach ($files as $file) {
                $this->storeAttachment->handle($author, $task, $audience, $file, $comment);
            }

            foreach ($attachmentsToCopy as $attachment) {
                $this->copyAttachment->handle($author, $attachment, $audience, $comment);
            }

            $this->recordActivity->commentPosted($comment, $task);

            return $comment;
        });

        if ($source === CommentSource::Web) {
            RateLimiter::hit($rateLimitKey, self::WEB_RATE_LIMIT_SECONDS);
        }

        CommentPosted::dispatch($comment);

        return $comment;
    }

    /**
     * The source comment's files chosen for a transfer. Ids of other files are ignored.
     *
     * @param  array<int, int|string>  $copyAttachmentIds
     * @return Collection<int, Attachment>
     *
     * @throws AuthorizationException when the author may not transfer the comment (404)
     * @throws ValidationException when the transfer does not land on the other side of the same task
     */
    private function attachmentsToCopy(User $author, Task $task, Side $side, ?Comment $transferredFrom, array $copyAttachmentIds): Collection
    {
        if ($transferredFrom === null) {
            if ($copyAttachmentIds !== []) {
                throw ValidationException::withMessages(['attachments' => __('Files can only be copied when transferring a comment.')]);
            }

            return new Collection;
        }

        Gate::forUser($author)->authorize('transfer', $transferredFrom);

        if ($transferredFrom->task_id !== $task->getKey() || $side !== $transferredFrom->side->opposite()) {
            throw ValidationException::withMessages(['side' => __('A comment can only be transferred to the other side of its own task.')]);
        }

        if ($copyAttachmentIds === []) {
            return new Collection;
        }

        return $transferredFrom->attachments()
            ->whereKey(array_map(intval(...), $copyAttachmentIds))
            ->orderBy('id')
            ->get();
    }

    /**
     * The users to notify, which must all be able to see the side. The author is never notified.
     *
     * @param  array<int, int|string>  $notifyUserIds
     * @return list<int>
     *
     * @throws ValidationException when a user can't see the side
     */
    private function recipientIds(Task $task, Side $side, User $author, array $notifyUserIds): array
    {
        $requested = array_values(array_diff(
            array_unique(array_map(intval(...), $notifyUserIds)),
            [$author->getKey()],
        ));

        if ($requested === []) {
            return [];
        }

        $notifiable = $this->notifiableUsers->for($task, $side)->modelKeys();

        if (array_diff($requested, $notifiable) !== []) {
            throw ValidationException::withMessages(['notify' => __('Only people who can see this side of the task can be notified.')]);
        }

        return $requested;
    }
}
