<?php

namespace App\Actions\Time;

use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;
use Exception;

/**
 * Dates as the user sees them. Time entries are dated in the user's own timezone, so "today" and "this month" depend
 * on who is asking.
 */
class UserTime
{
    /**
     * The user's timezone, or the application's when the stored one is not a valid identifier.
     */
    public static function timezone(User $user): string
    {
        try {
            return (new DateTimeZone($user->timezone))->getName();
        } catch (Exception) {
            return (string) config('app.timezone');
        }
    }

    /**
     * The current moment in the user's timezone.
     */
    public static function now(User $user): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone($user));
    }

    /**
     * Today's date in the user's timezone (Y-m-d).
     */
    public static function today(User $user): string
    {
        return self::now($user)->toDateString();
    }

    /**
     * The current month in the user's timezone (Y-m).
     */
    public static function currentMonth(User $user): string
    {
        return self::now($user)->format('Y-m');
    }

    /**
     * The calendar date of a moment in the user's timezone (Y-m-d).
     */
    public static function dateOf(CarbonInterface $moment, User $user): string
    {
        return CarbonImmutable::instance($moment)->setTimezone(self::timezone($user))->toDateString();
    }

    /**
     * The first day of a Y-m month, or null when the value is not a valid month.
     */
    public static function parseMonth(?string $month): ?CarbonImmutable
    {
        if ($month === null || preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $month, $parts) !== 1) {
            return null;
        }

        $year = (int) $parts[1];

        if ($year < 2000 || $year > 2999) {
            return null;
        }

        return CarbonImmutable::create($year, (int) $parts[2], 1)?->startOfDay();
    }
}
