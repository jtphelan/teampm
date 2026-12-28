<?php

namespace Tests\Feature\Time;

use App\Actions\Time\UpdateTimeEntry;
use App\Actions\Time\UserTime;
use App\Enums\UserType;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class UpdateTimeEntryTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_subcontractor_changes_their_own_entry(): void
    {
        $this->travelTo('2026-11-26 12:00:00');
        $subcontractor = User::factory()->subcontractor()->create();
        $entry = TimeEntry::factory()->for($subcontractor)->create(['spent_on' => '2026-11-20', 'minutes' => 30, 'billable' => true]);

        app(UpdateTimeEntry::class)->handle($subcontractor, $entry, '2026-11-21', 45, 'Revised', false);

        $entry->refresh();
        $this->assertSame('2026-11-21', $entry->spent_on->toDateString());
        $this->assertSame(45, $entry->minutes);
        $this->assertSame('Revised', $entry->description);
        $this->assertFalse($entry->billable);
    }

    public function test_admin_changes_anyones_entry_dated_in_the_owners_timezone(): void
    {
        $this->travelTo('2026-11-27 03:00:00');
        $admin = User::factory()->admin()->create(['timezone' => 'UTC']);
        $subcontractor = User::factory()->subcontractor()->create(['timezone' => 'America/Chicago']);
        $entry = TimeEntry::factory()->for($subcontractor)->create(['spent_on' => '2026-11-20']);

        app(UpdateTimeEntry::class)->handle($admin, $entry, '2026-11-26', 60, null, true);

        $this->assertSame('2026-11-26', $entry->refresh()->spent_on->toDateString());
        $this->expectException(ValidationException::class);
        app(UpdateTimeEntry::class)->handle($admin, $entry, '2026-11-27', 60, null, true);
    }

    public function test_hides_other_peoples_entries_from_subcontractors(): void
    {
        $entry = TimeEntry::factory()->create(['minutes' => 30]);

        $this->assertDeniedAsNotFound(fn () => app(UpdateTimeEntry::class)->handle(User::factory()->subcontractor()->create(), $entry, now(), 60, null, true));
        $this->assertSame(30, $entry->refresh()->minutes);
    }

    public function test_time_does_not_exist_for_clients(): void
    {
        $entry = TimeEntry::factory()->create(['minutes' => 30]);

        $this->assertDeniedAsNotFound(fn () => app(UpdateTimeEntry::class)->handle($this->userOfType(UserType::Client), $entry, now(), 60, null, true));
        $this->assertSame(30, $entry->refresh()->minutes);
    }

    public function test_rejects_invalid_minutes_and_keeps_the_entry(): void
    {
        $subcontractor = User::factory()->subcontractor()->create();
        $entry = TimeEntry::factory()->for($subcontractor)->create(['minutes' => 30]);

        try {
            app(UpdateTimeEntry::class)->handle($subcontractor, $entry, UserTime::today($subcontractor), 0, null, true);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('minutes', $exception->errors());
        }

        $this->assertSame(30, $entry->refresh()->minutes);
    }
}
