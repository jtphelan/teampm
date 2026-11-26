<?php

namespace App\Enums;

enum TaskStatus: string
{
    case NotStarted = 'not_started';
    case InProgress = 'in_progress';
    case QualityAssurance = 'qa';
    case Completed = 'completed';

    public function label(): string
    {
        return match ($this) {
            self::NotStarted => 'Not started',
            self::InProgress => 'In progress',
            self::QualityAssurance => 'QA',
            self::Completed => 'Completed',
        };
    }

    /**
     * The Flux badge color for this status.
     */
    public function color(): string
    {
        return match ($this) {
            self::NotStarted => 'zinc',
            self::InProgress => 'blue',
            self::QualityAssurance => 'amber',
            self::Completed => 'green',
        };
    }
}
