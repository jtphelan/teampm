<?php

namespace App\Enums;

enum InboundEmailStatus: string
{
    case Pending = 'pending';
    case Processed = 'processed';
    case Rejected = 'rejected';
    case Ignored = 'ignored';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Processed => 'Processed',
            self::Rejected => 'Rejected',
            self::Ignored => 'Ignored',
        };
    }
}
