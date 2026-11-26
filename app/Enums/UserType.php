<?php

namespace App\Enums;

enum UserType: string
{
    case Admin = 'admin';
    case Client = 'client';
    case Subcontractor = 'subcontractor';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::Client => 'Client',
            self::Subcontractor => 'Subcontractor',
        };
    }

    /**
     * The task sides a user of this type may see.
     *
     * @return list<Side>
     */
    public function sides(): array
    {
        return match ($this) {
            self::Admin => [Side::Client, Side::Subcontractor],
            self::Client => [Side::Client],
            self::Subcontractor => [Side::Subcontractor],
        };
    }

    /**
     * The user types whose people a user of this type may see unmasked.
     *
     * @return list<UserType>
     */
    public function visibleUserTypes(): array
    {
        return match ($this) {
            self::Admin => [self::Admin, self::Client, self::Subcontractor],
            self::Client => [self::Admin, self::Client],
            self::Subcontractor => [self::Admin, self::Subcontractor],
        };
    }

    /**
     * The task and task list flag that hides records from this user type. Admins are never hidden from.
     */
    public function hiddenFlagColumn(): ?string
    {
        return match ($this) {
            self::Admin => null,
            self::Client => 'hidden_from_clients',
            self::Subcontractor => 'hidden_from_subcontractors',
        };
    }
}
