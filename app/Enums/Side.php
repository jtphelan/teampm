<?php

namespace App\Enums;

use ValueError;

enum Side: string
{
    case Client = 'client';
    case Subcontractor = 'subcontractor';

    public function label(): string
    {
        return match ($this) {
            self::Client => 'Client',
            self::Subcontractor => 'Subcontractor',
        };
    }

    /**
     * The single-letter code used in reply addresses.
     */
    public function code(): string
    {
        return match ($this) {
            self::Client => 'c',
            self::Subcontractor => 's',
        };
    }

    /**
     * Resolve a side from its single-letter code.
     *
     * @throws ValueError when the code is not a known side code
     */
    public static function fromCode(string $code): self
    {
        foreach (self::cases() as $side) {
            if ($side->code() === $code) {
                return $side;
            }
        }

        throw new ValueError(sprintf('"%s" is not a valid side code for enum %s', $code, self::class));
    }

    public function opposite(): self
    {
        return match ($this) {
            self::Client => self::Subcontractor,
            self::Subcontractor => self::Client,
        };
    }

    /**
     * The task column holding this side's description.
     */
    public function descriptionColumn(): string
    {
        return match ($this) {
            self::Client => 'client_description',
            self::Subcontractor => 'subcontractor_description',
        };
    }

    /**
     * The task and task list flag that hides records from the users on this side.
     */
    public function hiddenFlagColumn(): string
    {
        return match ($this) {
            self::Client => 'hidden_from_clients',
            self::Subcontractor => 'hidden_from_subcontractors',
        };
    }
}
