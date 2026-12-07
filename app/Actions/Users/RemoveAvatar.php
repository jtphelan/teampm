<?php

namespace App\Actions\Users;

use App\Models\User;
use Illuminate\Contracts\Filesystem\Factory as Filesystems;

/**
 * Removes a user's profile photo, so they show their initials again.
 */
class RemoveAvatar
{
    public function __construct(private Filesystems $filesystems) {}

    public function handle(User $user): void
    {
        $path = $user->avatar_path;

        if ($path === null) {
            return;
        }

        $user->forceFill(['avatar_path' => null])->save();

        $this->filesystems->disk(UpdateAvatar::DISK)->delete($path);
    }
}
