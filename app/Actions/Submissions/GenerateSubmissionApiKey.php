<?php

namespace App\Actions\Submissions;

use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class GenerateSubmissionApiKey
{
    /**
     * The prefix every key starts with, so a leaked key is easy to recognise.
     */
    public const string PREFIX = 'tpm_';

    /**
     * Give the project a new API key for submitting tasks, replacing any previous key at once. Only the key's SHA-256
     * hash and its last four characters are stored; the plain key is returned this once.
     *
     * @throws AuthorizationException when the actor may not view (404) or update (403) the project
     */
    public function handle(Project $project, User $actor): string
    {
        Gate::forUser($actor)->authorize('update', $project);

        $plainKey = self::PREFIX.Str::random(40);

        $project->forceFill([
            'submission_api_key_hash' => hash('sha256', $plainKey),
            'submission_api_key_hint' => substr($plainKey, -4),
            'submission_api_key_created_at' => now(),
        ])->save();

        return $plainKey;
    }
}
