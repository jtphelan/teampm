<?php

namespace Tests\Feature\Invitations;

use App\Actions\Admin\Invitations\AcceptInvitation;
use App\Actions\Admin\Invitations\ResendInvitation;
use App\Models\Invitation;
use App\Models\User;
use App\Notifications\InvitationNotification;
use App\Notifications\NewInvitationRequestedNotification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Invitations\Concerns\InteractsWithInvitations;
use Tests\TestCase;

class ForgotPasswordInvitationTest extends TestCase
{
    use InteractsWithInvitations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_a_pending_invitation_is_emailed_again_with_a_new_link_and_the_same_expiry(): void
    {
        $this->freezeSecond();
        $invitation = $this->invitationWithToken('old-token', attributes: ['email' => 'casey@example.com', 'expires_at' => now()->addDays(2)]);

        $this->forgotPassword('Casey@Example.com');

        $newToken = $this->invitationTokenSentTo('casey@example.com');
        $acceptInvitation = app(AcceptInvitation::class);
        $this->assertNull($acceptInvitation->find('old-token'));
        $this->assertNull($acceptInvitation->refusal($acceptInvitation->find($newToken)));
        $this->assertDatabaseHas('invitations', [
            'id' => $invitation->id,
            'invited_by_id' => $invitation->invited_by_id,
            'expires_at' => now()->addDays(2),
        ]);
    }

    public function test_an_expired_invitation_is_not_renewed_and_its_inviter_is_asked_to_resend_it(): void
    {
        $inviter = User::factory()->admin()->create();
        $bystander = User::factory()->admin()->create();
        $invitation = $this->invitationWithToken('old-token', Invitation::factory()->expired(), ['email' => 'casey@example.com', 'invited_by_id' => $inviter->id]);

        $this->forgotPassword('Casey@Example.com')
            ->assertSessionHas('status', 'This invitation has expired. We’ve sent a message to the admin to send you a new invite link.');

        $this->assertTrue($invitation->refresh()->isExpired());
        $this->assertSame(hash('sha256', 'old-token'), $invitation->token_hash);
        Notification::assertSentOnDemandTimes(InvitationNotification::class, 0);
        Notification::assertNotSentTo($bystander, NewInvitationRequestedNotification::class);
        Notification::assertSentTo($inviter, NewInvitationRequestedNotification::class, function (NewInvitationRequestedNotification $notification) use ($inviter): bool {
            $mail = $notification->toMail($inviter);

            $this->assertTrue($notification->shouldSend($inviter, 'mail'));
            $this->assertSame('casey@example.com needs a new invitation', $mail->subject);
            $this->assertContains('casey@example.com is trying to accept their invitation to '.config('app.name').', but it has expired. Please send them a new one.', $mail->introLines);
            $this->assertSame(route('admin.people.index', ['tab' => 'invitations']), $mail->actionUrl);

            return true;
        });
    }

    public function test_every_active_admin_is_asked_when_the_inviter_was_deactivated(): void
    {
        $inviter = User::factory()->admin()->create(['deactivated_at' => now()]);
        $admin = User::factory()->admin()->create();
        $client = User::factory()->client()->create();
        $invitation = Invitation::factory()->create(['invited_by_id' => $inviter->id]);

        $this->forgotPassword($invitation->email)
            ->assertSessionHas('status', 'This invitation is no longer valid. We’ve sent a message to the admin to send you a new invite link.');

        Notification::assertSentTo($admin, NewInvitationRequestedNotification::class);
        Notification::assertNotSentTo([$inviter, $client], NewInvitationRequestedNotification::class);
        Notification::assertCount(1);
    }

    public function test_admins_are_emailed_about_the_same_invitation_at_most_once_a_day(): void
    {
        $invitation = Invitation::factory()->expired()->create();

        $this->forgotPassword($invitation->email);
        $this->forgotPassword($invitation->email)->assertSessionHas('status', 'This invitation has expired. We’ve sent a message to the admin to send you a new invite link.');
        Notification::assertSentTimes(NewInvitationRequestedNotification::class, 1);

        $this->travel(25)->hours();
        $this->forgotPassword($invitation->email);
        Notification::assertSentTimes(NewInvitationRequestedNotification::class, 2);
    }

    public function test_a_queued_email_to_the_admin_is_dropped_once_the_invitation_was_resent(): void
    {
        $admin = User::factory()->admin()->create();
        $invitation = Invitation::factory()->expired()->create();
        $notification = new NewInvitationRequestedNotification($invitation);

        app(ResendInvitation::class)->handle($admin, $invitation);

        $this->assertFalse($notification->shouldSend($admin, 'mail'));
    }

    public function test_the_answer_does_not_reveal_a_pending_invitation(): void
    {
        $invitation = Invitation::factory()->create();

        $invited = $this->forgotPassword($invitation->email);
        $status = session('status');
        $unknown = $this->forgotPassword('nobody@example.com');

        $this->assertNotNull($status);
        $this->assertSame($status, session('status'));
        $this->assertSame($invited->headers->get('Location'), $unknown->headers->get('Location'));
        Notification::assertCount(1);
    }

    public function test_the_same_invitation_is_emailed_at_most_once_a_minute(): void
    {
        $invitation = Invitation::factory()->create();

        $this->forgotPassword($invitation->email);
        $this->forgotPassword($invitation->email);
        Notification::assertSentOnDemandTimes(InvitationNotification::class, 1);

        $this->travel(61)->seconds();
        $this->forgotPassword($invitation->email);
        Notification::assertSentOnDemandTimes(InvitationNotification::class, 2);
    }

    public function test_an_address_with_an_account_only_gets_the_password_reset_link(): void
    {
        $user = User::factory()->create();
        $this->invitationWithToken('old-token', attributes: ['email' => $user->email]);

        $this->forgotPassword($user->email);

        Notification::assertSentTo($user, ResetPassword::class);
        Notification::assertSentOnDemandTimes(InvitationNotification::class, 0);
        $this->assertNotNull(app(AcceptInvitation::class)->find('old-token'));
    }

    public function test_an_accepted_invitation_sends_nothing(): void
    {
        $invitation = Invitation::factory()->accepted()->create();

        $this->forgotPassword($invitation->email);

        Notification::assertNothingSent();
    }

    /**
     * @return TestResponse<Response>
     */
    private function forgotPassword(string $email): TestResponse
    {
        return $this->from(route('password.request'))
            ->post(route('password.email'), ['email' => $email])
            ->assertRedirect(route('password.request'));
    }
}
