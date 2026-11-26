<?php

namespace Tests\Feature\Invitations;

use App\Actions\Admin\Invitations\RevokeInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Invitations\Concerns\InteractsWithInvitations;
use Tests\TestCase;

class RevokeInvitationTest extends TestCase
{
    use InteractsWithInvitations, RefreshDatabase;

    public function test_a_revoked_invitation_link_stops_working(): void
    {
        $invitation = $this->invitationWithToken('revoked-token');

        app(RevokeInvitation::class)->handle(User::factory()->admin()->create(), $invitation);

        $this->assertModelMissing($invitation);
        $this->get(route('invitations.accept', 'revoked-token'))
            ->assertOk()
            ->assertSee(__('This invitation link isn’t valid. Check that you copied the whole link from the email.'))
            ->assertDontSee(__('Create account'));
    }
}
