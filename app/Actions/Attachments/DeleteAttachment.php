<?php

namespace App\Actions\Attachments;

use App\Models\Attachment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Filesystem\Factory as Filesystems;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DeleteAttachment
{
    public function __construct(private Filesystems $filesystems) {}

    /**
     * Delete a file for good. The stored object is removed once the surrounding transaction commits, so a rollback
     * never leaves a row pointing at a missing object.
     *
     * @throws AuthorizationException when the actor may not delete the file
     */
    public function handle(User $actor, Attachment $attachment): void
    {
        Gate::forUser($actor)->authorize('delete', $attachment);

        $disk = $this->filesystems->disk($attachment->disk);
        $path = $attachment->path;

        $attachment->delete();

        DB::afterCommit(fn () => $disk->delete($path));
    }
}
