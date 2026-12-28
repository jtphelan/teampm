<?php

namespace App\Enums;

enum SubmissionSource: string
{
    case Form = 'form';
    case Api = 'api';

    public function label(): string
    {
        return match ($this) {
            self::Form => 'Public form',
            self::Api => 'API',
        };
    }
}
