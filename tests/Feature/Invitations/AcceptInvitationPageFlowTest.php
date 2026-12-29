<?php

namespace Tests\Feature\Invitations;

use App\Actions\Admin\Invitations\InviteUser;
use App\Enums\UserType;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\User;
use App\Notifications\InvitationNotification;
use App\Notifications\NewInvitationRequestedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Feature\Invitations\Concerns\InteractsWithInvitations;
use Tests\TestCase;

class AcceptInvitationPageFlowTest extends TestCase
{
    use InteractsWithInvitations, RefreshDatabase;

    public function test_an_invited_client_accepts_and_lands_signed_in_on_their_projects(): void
    {
        Notification::fake([InvitationNotification::class]);
        $project = Project::factory()->create(['name' => 'Website Redesign']);
        app(InviteUser::class)->handle(User::factory()->admin()->create(), 'casey@example.com', UserType::Client, $project->company, [$project->id]);
        $token = $this->invitationTokenSentTo('casey@example.com');

        Livewire::test('pages::invitations.accept', ['token' => $token])
            ->assertSee('casey@example.com')
            ->set('name', 'Casey Client')
            ->set('password', 'a-secret-password')
            ->set('password_confirmation', 'a-secret-password')
            ->call('accept')
            ->assertHasNoErrors()
            ->assertRedirect(route('projects.index'));

        $user = User::query()->where('email', 'casey@example.com')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($user->hasVerifiedEmail());
        $this->get(route('projects.index'))->assertOk();
    }

    public function test_a_failed_attempt_keeps_the_invitation_pending_and_clears_the_password(): void
    {
        $invitation = $this->invitationWithToken('valid-token');

        Livewire::test('pages::invitations.accept', ['token' => 'valid-token'])
            ->set('name', '')
            ->set('password', 'a-secret-password')
            ->set('password_confirmation', 'a-secret-password')
            ->call('accept')
            ->assertHasErrors(['name' => 'required'])
            ->assertSet('password', '')
            ->assertNoRedirect();

        $this->assertGuest();
        $this->assertFalse($invitation->fresh()?->isAccepted());
    }

    public function test_an_expired_link_asks_the_inviter_to_resend_it_once_whichever_way_the_person_tries(): void
    {
        Notification::fake();
        $invitation = $this->invitationWithToken('expired-token', Invitation::factory()->expired());
        $message = 'This invitation has expired. We’ve sent a message to the admin to send you a new invite link.';

        $this->get(route('invitations.accept', 'expired-token'))
            ->assertOk()
            ->assertSee($message)
            ->assertDontSee(__('Create account'));
        $this->get(route('invitations.accept', 'expired-token'))->assertSee($message);
        $this->post(route('password.email'), ['email' => $invitation->email])->assertSessionHas('status', $message);

        Notification::assertSentToTimes($invitation->invitedBy, NewInvitationRequestedNotification::class, 1);
        Notification::assertCount(1);
    }

    public function test_an_invitation_that_expires_while_the_form_is_open_also_asks_the_inviter(): void
    {
        Notification::fake();
        $invitation = $this->invitationWithToken('valid-token');

        $page = Livewire::test('pages::invitations.accept', ['token' => 'valid-token'])
            ->set('name', 'Casey Client')
            ->set('password', 'a-secret-password')
            ->set('password_confirmation', 'a-secret-password');
        Notification::assertNothingSent();

        $this->travel(8)->days();
        $page->call('accept')
            ->assertNoRedirect()
            ->assertSee('This invitation has expired. We’ve sent a message to the admin to send you a new invite link.');

        $this->assertGuest();
        Notification::assertSentToTimes($invitation->invitedBy, NewInvitationRequestedNotification::class, 1);
    }

    public function test_an_accepted_link_points_to_the_login_page(): void
    {
        $this->invitationWithToken('used-token', Invitation::factory()->accepted());

        $this->get(route('invitations.accept', 'used-token'))
            ->assertOk()
            ->assertSee(__('This invitation has already been accepted. Log in to continue.'))
            ->assertSee(route('login'));
    }
}
