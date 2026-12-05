<?php

namespace App\Actions\Submissions;

use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Str;

class ResolveSubmitter
{
    /**
     * Decide whether an address may send tasks to the project. Allowed are the project's active client members, active
     * clients of the project's company whose domain is approved (they join the project), and unknown addresses on an
     * approved domain (an account is created). Admins, subcontractors, other companies' clients and deactivated users
     * are refused; callers show every refusal the same way, so the reason never leaks.
     */
    public function handle(Project $project, string $email): ?Submitter
    {
        $email = self::normalizeEmail($email);
        $domainApproved = in_array(self::domainOf($email), $project->submissionDomains(), true);

        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if ($user === null) {
            return $domainApproved ? new Submitter($email, null, true) : null;
        }

        if (! $user->isActive() || ! $user->isClient() || $user->company_id !== $project->company_id) {
            return null;
        }

        if ($project->members()->whereKey($user->getKey())->exists()) {
            return new Submitter($email, $user, false);
        }

        return $domainApproved ? new Submitter($email, $user, true) : null;
    }

    public static function normalizeEmail(string $email): string
    {
        return Str::lower(trim($email));
    }

    /**
     * The part of the address after its last "@", lowercased.
     */
    public static function domainOf(string $email): string
    {
        return Str::lower(Str::afterLast(trim($email), '@'));
    }
}
