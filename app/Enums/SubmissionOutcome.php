<?php

namespace App\Enums;

enum SubmissionOutcome: string
{
    case Submitted = 'submitted';
    case ConfirmationSent = 'confirmation_sent';

    public function label(): string
    {
        return match ($this) {
            self::Submitted => 'Submitted',
            self::ConfirmationSent => 'Confirmation sent',
        };
    }
}
