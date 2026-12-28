<?php

namespace App\Actions\Attachments;

use App\Actions\Activity\RecordActivity;
use App\Enums\AttachmentAudience;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Filesystem\Factory as Filesystems;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class CopyAttachment
{
    public function __construct(private Filesystems $filesystems, private RecordActivity $recordActivity) {}

    /**
     * Copy a file into a new, independent attachment on the same task for another audience, optionally as part of a
     * comment. The stored object is duplicated under a new path; the copy never shares a row or object with its
     * source, and the actor becomes its uploader.
     *
     * @throws AuthorizationException when the actor can't view the file, or is not an admin (404)
     * @throws InvalidArgumentException when the file is a project file, or the comment is on another task or side
     */
    public function handle(User $actor, Attachment $source, AttachmentAudience $audience, ?Comment $comment = null): Attachment
    {
        $gate = Gate::forUser($actor);
        $gate->authorize('view', $source);

        if (! $actor->isAdmin()) {
            Response::denyAsNotFound()->authorize();
        }

        $task = $source->task;

        if ($task === null) {
            throw new InvalidArgumentException('Only files on a task can be copied to another side.');
        }

        $gate->authorize('create', [Attachment::class, $task, $audience]);

        if ($comment !== null && ($comment->task_id !== $source->task_id || AttachmentAudience::forSide($comment->side) !== $audience)) {
            throw new InvalidArgumentException('A comment’s files must belong to its task and take its side.');
        }

        $disk = $this->filesystems->disk($source->disk);
        $path = 'tasks/'.$source->task_id.'/'.Str::ulid();

        $disk->copy($source->path, $path);

        $copy = new Attachment([
            'disk' => $source->disk,
            'path' => $path,
            'original_name' => $source->original_name,
            'mime_type' => $source->mime_type,
            'size' => $source->size,
            'checksum_sha256' => $source->checksum_sha256,
        ]);
        $copy->forceFill([
            'task_id' => $source->task_id,
            'comment_id' => $comment?->getKey(),
            'audience' => $audience,
            'uploader_id' => $actor->getKey(),
        ]);

        DB::afterRollBack(fn () => $disk->delete($path));

        try {
            DB::transaction(function () use ($copy): void {
                $copy->save();

                $this->recordActivity->fileUploaded($copy);
            });
        } catch (Throwable $exception) {
            $disk->delete($path);

            throw $exception;
        }

        return $copy;
    }
}
