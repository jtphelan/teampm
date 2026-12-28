<?php

namespace App\Actions\Import\Teamwork;

use App\Enums\Side;
use App\Models\User;

/**
 * The TeamPM user behind each Teamwork person.
 */
class ImportedPeople
{
    /**
     * @param  array<int, User>  $users  by Teamwork id
     * @param  array<int, string>  $formerNames  the names of people who share a placeholder account, by Teamwork id
     * @param  array<int, string>  $timezones  by Teamwork id
     */
    public function __construct(private array $users, private array $formerNames, private array $timezones, public readonly User $owner) {}

    /**
     * The user behind a Teamwork person. The owner stands in for anyone Teamwork doesn't name.
     */
    public function user(?int $personId): User
    {
        return $this->users[$personId ?? 0] ?? $this->owner;
    }

    /**
     * The real name of someone who shares a placeholder account, or null for anyone with their own.
     */
    public function formerName(?int $personId): ?string
    {
        return $this->formerNames[$personId ?? 0] ?? null;
    }

    /**
     * Someone's name as the given side may read it, or their real name when only admins read it. Clients and
     * subcontractors never learn each other's names.
     */
    public function nameFor(?int $personId, ?Side $reader): string
    {
        $user = $this->user($personId);

        if ($reader === null || $user->isAdmin() || $user->canSeeSide($reader)) {
            return $this->formerName($personId) ?? $user->name;
        }

        return $user->isClient() ? 'Client' : 'Team';
    }

    /**
     * The side someone's own words belong on: theirs, or for an admin the given one.
     */
    public function sideOf(?int $personId, Side $default): Side
    {
        $user = $this->user($personId);

        return $user->isAdmin() ? $default : $user->visibleSides()[0];
    }

    public function timezone(?int $personId): string
    {
        return $this->timezones[$personId ?? 0] ?? $this->user($personId)->timezone;
    }
}
