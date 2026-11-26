<?php

namespace App\Actions\Time\Concerns;

use App\Models\User;

trait SerializesTimerChanges
{
    /**
     * Lock the user's row for the rest of the transaction, so concurrent starts and stops of the user's timer run one
     * after another. The timer row can't be locked instead: before the first start there is no row to lock. Call it
     * first in the transaction, so every timer change takes its locks in the same order.
     */
    protected function lockTimerOwner(User $user): void
    {
        User::query()->whereKey($user->getKey())->lockForUpdate()->value('id');
    }
}
