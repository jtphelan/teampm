<?php

namespace App\Actions\Submissions;

use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

class RemoveSubmissionDomain
{
    /**
     * Stop approving an email domain. Existing members on it stay members and can still send tasks; new addresses on
     * it are refused, including submissions still waiting for confirmation.
     *
     * @throws AuthorizationException when the actor may not view (404) or update (403) the project
     */
    public function handle(Project $project, string $domain, User $actor): Project
    {
        Gate::forUser($actor)->authorize('update', $project);

        $domain = AddSubmissionDomain::normalize($domain);
        $domains = array_values(array_filter($project->submissionDomains(), fn (string $approved): bool => $approved !== $domain));

        $project->forceFill(['submission_domains' => $domains === [] ? null : $domains])->save();

        return $project;
    }
}
