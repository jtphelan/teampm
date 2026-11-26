<?php

namespace Tests\Feature\Invitations;

use App\Actions\Admin\Invitations\InviteUser;
use App\Enums\UserType;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\User;
use App\Notifications\InvitationNotification;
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

    public function test_an_expired_link_explains_itself_instead_of_showing_the_form(): void
    {
        $this->invitationWithToken('expired-token', Invitation::factory()->expired());

        $this->get(route('invitations.accept', 'expired-token'))
            ->assertOk()
            ->assertSee(__('This invitation has expired. Ask the person who invited you to send a new one.'))
            ->assertDontSee(__('Create account'));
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
