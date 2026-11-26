<?php

namespace App\Enums;

enum CommentSource: string
{
    case Web = 'web';
    case Email = 'email';

    public function label(): string
    {
        return match ($this) {
            self::Web => 'Web',
            self::Email => 'Email',
        };
    }
}
