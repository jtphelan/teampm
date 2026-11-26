<?php

namespace App\Actions\Admin\People;

use App\Actions\Time\StopTimer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class DeactivateUser
{
    public function __construct(private StopTimer $stopTimer) {}

    /**
     * Deactivate a person so they can no longer sign in or reply by email. Their sessions and "remember me" token are
     * revoked, their signed reply addresses stop working, and a running timer is stopped and recorded as a time entry. Deactivating a deactivated
     * user changes nothing.
     *
     * @throws AuthorizationException when the actor may not deactivate the user (for example, themselves)
     */
    public function handle(User $actor, User $user): void
    {
        Gate::forUser($actor)->authorize('deactivate', $user);

        if (! $user->isActive()) {
            return;
        }

        DB::transaction(function () use ($user): void {
            $user->forceFill([
                'deactivated_at' => now(),
                'reply_token_version' => $user->reply_token_version + 1,
                'remember_token' => Str::random(60),
            ])->save();

            DB::connection(config('session.connection'))
                ->table(config('session.table', 'sessions'))
                ->where('user_id', $user->getKey())
                ->delete();

            $this->stopTimer->handle($user);
        });
    }
}
