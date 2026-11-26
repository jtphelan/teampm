<?php

namespace App\Actions\Time\Concerns;

use App\Actions\Time\UserTime;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

trait ValidatesTimeEntries
{
    /**
     * The longest single entry: one day.
     */
    protected const int MAX_ENTRY_MINUTES = 1440;

    /**
     * Validate a manual entry. The date is a calendar date in the owner's timezone and may not be in the future there.
     * Errors carry the keys spent_on, minutes and description.
     *
     * @return array{spent_on: string, minutes: int, description: string|null, billable: bool}
     *
     * @throws ValidationException when the date, the minutes or the description is invalid
     */
    protected function validatedEntry(User $owner, CarbonInterface|string $spentOn, int $minutes, ?string $description, bool $billable): array
    {
        $date = $spentOn instanceof CarbonInterface ? $spentOn->format('Y-m-d') : trim($spentOn);
        $description = $description === null || trim($description) === '' ? null : trim($description);

        Validator::make(
            ['spent_on' => $date, 'minutes' => $minutes, 'description' => $description],
            [
                'spent_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.UserTime::today($owner)],
                'minutes' => ['required', 'integer', 'min:1', 'max:'.self::MAX_ENTRY_MINUTES],
                'description' => ['nullable', 'string', 'max:2000'],
            ],
            [
                'spent_on.before_or_equal' => __('Time can’t be logged on a future date.'),
                'minutes.min' => __('Log at least one minute.'),
                'minutes.max' => __('An entry can be at most 24 hours.'),
            ],
            [
                'spent_on' => __('date'),
            ],
        )->validate();

        return [
            'spent_on' => $date,
            'minutes' => $minutes,
            'description' => $description,
            'billable' => $billable,
        ];
    }
}
