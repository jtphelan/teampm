<?php

namespace App\Actions\Submissions;

use App\Models\User;

/**
 * Someone allowed to send tasks to a project through its public form or API: an existing client (who may still need
 * adding to the project) or, when $user is null, a new address on an approved domain.
 */
final readonly class Submitter
{
    public function __construct(
        public string $email,
        public ?User $user,
        public bool $needsMembership,
    ) {}

    /**
     * Whether the address has been proven: an existing user with a verified email. Anyone else must confirm the
     * emailed link before their task is created.
     */
    public function isVerified(): bool
    {
        return $this->user?->hasVerifiedEmail() ?? false;
    }
}
