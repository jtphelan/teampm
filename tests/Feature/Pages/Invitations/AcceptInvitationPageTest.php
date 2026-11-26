<?php

namespace Tests\Feature\Pages\Invitations;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AcceptInvitationPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_can_open_an_invitation_link(): void
    {
        $this->get(route('invitations.accept', 'some-token'))
            ->assertOk()
            ->assertSee(__('Accept invitation'));
    }

    public function test_signed_in_users_are_redirected_away_from_invitation_links(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('invitations.accept', 'some-token'))
            ->assertRedirect(route('dashboard'));
    }
}
