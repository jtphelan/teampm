<?php

namespace App\Actions\Submissions;

use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

class RevokeSubmissionApiKey
{
    /**
     * Remove the project's API key, so requests made with it are refused.
     *
     * @throws AuthorizationException when the actor may not view (404) or update (403) the project
     */
    public function handle(Project $project, User $actor): Project
    {
        Gate::forUser($actor)->authorize('update', $project);

        $project->forceFill([
            'submission_api_key_hash' => null,
            'submission_api_key_hint' => null,
            'submission_api_key_created_at' => null,
        ])->save();

        return $project;
    }
}
