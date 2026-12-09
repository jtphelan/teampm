<?php

namespace App\Enums;

use App\Models\User;

enum AttachmentAudience: string
{
    case Client = 'client';
    case Subcontractor = 'subcontractor';
    case Both = 'both';

    /**
     * Project files, notebooks and activities only: visible to admins and nobody else. Never used for task files.
     */
    case AdminsOnly = 'admins';

    public function label(): string
    {
        return match ($this) {
            self::Client => 'Client',
            self::Subcontractor => 'Subcontractor',
            self::Both => 'Both sides',
            self::AdminsOnly => 'Admins only',
        };
    }

    /**
     * Determine whether users on the given side may see files with this audience.
     */
    public function includes(Side $side): bool
    {
        return match ($this) {
            self::Both => true,
            self::Client => $side === Side::Client,
            self::Subcontractor => $side === Side::Subcontractor,
            self::AdminsOnly => false,
        };
    }

    /**
     * The single-side audience for the given side.
     */
    public static function forSide(Side $side): self
    {
        return match ($side) {
            Side::Client => self::Client,
            Side::Subcontractor => self::Subcontractor,
        };
    }

    /**
     * The audiences a task file may have: every one except Admins only.
     *
     * @return list<self>
     */
    public static function forTasks(): array
    {
        return [self::Client, self::Subcontractor, self::Both];
    }

    /**
     * The audiences whose files the given user may see. Admins see every audience, Admins only included.
     *
     * @return list<self>
     */
    public static function visibleTo(User $user): array
    {
        if ($user->isAdmin()) {
            return self::cases();
        }

        $sides = $user->visibleSides();

        return array_values(array_filter(
            self::cases(),
            function (self $audience) use ($sides): bool {
                foreach ($sides as $side) {
                    if ($audience->includes($side)) {
                        return true;
                    }
                }

                return false;
            },
        ));
    }
}
