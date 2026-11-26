<?php

namespace App\Actions\Time;

/**
 * Formats logged minutes for display and export.
 */
class Duration
{
    /**
     * Hours and minutes, for example 90 → "1:30".
     */
    public static function clock(int $minutes): string
    {
        return intdiv($minutes, 60).':'.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT);
    }

    /**
     * Decimal hours to two places, for example 90 → "1.50".
     */
    public static function hours(int $minutes): string
    {
        return number_format($minutes / 60, 2, '.', '');
    }

    /**
     * Split minutes into whole hours and the remaining minutes.
     *
     * @return array{hours: int, minutes: int}
     */
    public static function split(int $minutes): array
    {
        return ['hours' => intdiv($minutes, 60), 'minutes' => $minutes % 60];
    }
}
