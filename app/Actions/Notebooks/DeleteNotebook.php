<?php

namespace App\Actions\Notebooks;

use App\Models\Notebook;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

class DeleteNotebook
{
    /**
     * Move a notebook to the trash.
     *
     * @throws AuthorizationException when the actor may not delete the notebook (admins only)
     */
    public function handle(User $actor, Notebook $notebook): void
    {
        Gate::forUser($actor)->authorize('delete', $notebook);

        $notebook->delete();
    }
}
