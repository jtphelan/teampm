<?php

namespace App\Actions\Projects;

use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

class ArchiveProject
{
    /**
     * Archive a project, or bring an archived one back. Archiving an archived project keeps its original date.
     *
     * @throws AuthorizationException when the actor may not view (404) or archive (403) the project
     */
    public function handle(Project $project, bool $archived, User $actor): void
    {
        Gate::forUser($actor)->authorize('archive', $project);

        if ($archived === $project->isArchived()) {
            return;
        }

        $project->forceFill(['archived_at' => $archived ? now() : null])->save();
    }
}
