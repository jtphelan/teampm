<?php

namespace Tests\Feature\Invitations;

use App\Actions\Admin\Invitations\ResendInvitation;
use App\Models\Invitation;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Invitations\Concerns\InteractsWithInvitations;
use Tests\TestCase;

class ResendInvitationTest extends TestCase
{
    use InteractsWithInvitations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake([InvitationNotification::class]);
    }

    public function test_resending_emails_a_new_link_valid_for_seven_more_days_and_retires_the_old_one(): void
    {
        $this->freezeSecond();
        $invitation = $this->invitationWithToken('old-token', Invitation::factory()->expired());
        $admin = User::factory()->admin()->create();

        app(ResendInvitation::class)->handle($admin, $invitation);

        $newToken = $this->invitationTokenSentTo($invitation->email);
        $this->assertNotSame('old-token', $newToken);
        $this->assertDatabaseHas('invitations', [
            'id' => $invitation->id,
            'token_hash' => hash('sha256', $newToken),
            'invited_by_id' => $admin->id,
            'expires_at' => now()->addDays(7),
        ]);
    }

    public function test_rejects_an_accepted_invitation(): void
    {
        $invitation = $this->invitationWithToken('old-token', Invitation::factory()->accepted());

        try {
            app(ResendInvitation::class)->handle(User::factory()->admin()->create(), $invitation);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invitation', $exception->errors());
        }

        $this->assertDatabaseHas('invitations', ['id' => $invitation->id, 'token_hash' => hash('sha256', 'old-token')]);
        Notification::assertNothingSent();
    }
}
