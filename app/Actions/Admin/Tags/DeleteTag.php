<?php

namespace App\Actions\Admin\Tags;

use App\Models\Tag;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DeleteTag
{
    /**
     * Delete a tag, removing it from every task that has it, trashed tasks included.
     *
     * @throws AuthorizationException when the actor may not manage tags
     */
    public function handle(User $actor, Tag $tag): void
    {
        Gate::forUser($actor)->authorize('delete', $tag);

        DB::transaction(function () use ($tag): void {
            $tag->tasks()->detach();

            $tag->delete();
        });
    }
}
