<?php

namespace Tests\Feature\Time;

use App\Actions\Time\DeleteTimeEntry;
use App\Enums\UserType;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class DeleteTimeEntryTest extends TestCase
{
    use InteractsWithActions, InteractsWithPolicies, RefreshDatabase;

    public function test_subcontractor_deletes_their_own_entry(): void
    {
        $subcontractor = User::factory()->subcontractor()->create();
        $entry = TimeEntry::factory()->for($subcontractor)->create();

        app(DeleteTimeEntry::class)->handle($subcontractor, $entry);

        $this->assertModelMissing($entry);
    }

    public function test_admin_deletes_anyones_entry(): void
    {
        $entry = TimeEntry::factory()->create();

        app(DeleteTimeEntry::class)->handle(User::factory()->admin()->create(), $entry);

        $this->assertModelMissing($entry);
    }

    public function test_hides_other_peoples_entries_from_subcontractors_and_clients(): void
    {
        $entry = TimeEntry::factory()->create();

        $this->assertDeniedAsNotFound(fn () => app(DeleteTimeEntry::class)->handle(User::factory()->subcontractor()->create(), $entry));
        $this->assertDeniedAsNotFound(fn () => app(DeleteTimeEntry::class)->handle($this->userOfType(UserType::Client), $entry));
        $this->assertModelExists($entry);
    }
}
