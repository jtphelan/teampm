<?php

namespace App\Enums;

use App\Models\Task;
use App\Models\User;

enum AttachmentAudience: string
{
    case Client = 'client';
    case Subcontractor = 'subcontractor';
    case Both = 'both';

    /**
     * Visible to admins and nobody else: task files, project files, notebooks and activities.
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
     * The audiences a Teamwork project may be imported for (MigrationMap): every one except Admins only.
     *
     * @return list<self>
     */
    public static function forImportSources(): array
    {
        return [self::Client, self::Subcontractor, self::Both];
    }

    /**
     * The audience that fits who can see the task, its list's hidden flags included: the one side that sees it, or
     * Admins only when neither does. Null when both sides see it, because then the uploader has to choose.
     */
    public static function suggestedFor(Task $task): ?self
    {
        $list = $task->taskList;
        $clientsSeeIt = ! $task->hidden_from_clients && ! $list->hidden_from_clients;
        $subcontractorsSeeIt = ! $task->hidden_from_subcontractors && ! $list->hidden_from_subcontractors;

        return match (true) {
            $clientsSeeIt && $subcontractorsSeeIt => null,
            $clientsSeeIt => self::Client,
            $subcontractorsSeeIt => self::Subcontractor,
            default => self::AdminsOnly,
        };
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
