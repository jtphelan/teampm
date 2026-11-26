<?php

namespace App\Actions\Time;

use App\Actions\Time\Concerns\ValidatesTimeEntries;
use App\Models\TimeEntry;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class UpdateTimeEntry
{
    use ValidatesTimeEntries;

    /**
     * Change an entry's date, minutes, description and billable flag. The entry stays on its task. The date may not be
     * in the future in the entry owner's timezone.
     *
     * @throws AuthorizationException when the actor may not edit the entry (subcontractors may only edit their own)
     * @throws ValidationException when the date, the minutes or the description is invalid (keys spent_on, minutes,
     *                             description)
     */
    public function handle(User $actor, TimeEntry $timeEntry, CarbonInterface|string $spentOn, int $minutes, ?string $description, bool $billable): TimeEntry
    {
        Gate::forUser($actor)->authorize('update', $timeEntry);

        $owner = $timeEntry->user()->is($actor) ? $actor : $timeEntry->user()->firstOrFail();

        $timeEntry->fill($this->validatedEntry($owner, $spentOn, $minutes, $description, $billable));
        $timeEntry->save();

        return $timeEntry;
    }
}
