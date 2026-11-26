<?php

namespace Tests\Feature\Invitations;

use App\Actions\Admin\Invitations\InviteUser;
use App\Actions\Admin\Invitations\ResendInvitation;
use App\Enums\UserType;
use App\Models\Project;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Invitations\Concerns\InteractsWithInvitations;
use Tests\TestCase;

class InvitationNotificationTest extends TestCase
{
    use InteractsWithInvitations, RefreshDatabase;

    public function test_the_email_links_to_the_invitation_without_mentioning_any_project(): void
    {
        $this->freezeTime();
        Notification::fake([InvitationNotification::class]);
        $admin = User::factory()->admin()->create(['name' => 'Avery Admin']);
        $project = Project::factory()->create(['name' => 'Confidential Rebrand', 'description' => 'Secret launch plan']);

        app(InviteUser::class)->handle($admin, 'sam@example.com', UserType::Subcontractor, null, [$project->id]);

        Notification::assertSentOnDemand(InvitationNotification::class, function (InvitationNotification $notification, array $channels, AnonymousNotifiable $notifiable) use ($project): bool {
            $mail = $notification->toMail($notifiable);
            $html = (string) $mail->render();

            $this->assertSame(['mail'], $channels);
            $this->assertSame("You're invited to ".config('app.name'), $mail->subject);
            $this->assertSame(route('invitations.accept', $notification->token), $mail->actionUrl);
            $this->assertStringContainsString('Avery Admin', $html);
            $this->assertStringContainsString('This invitation expires on '.now()->addDays(7)->format('M j, Y').'.', $html);
            $this->assertStringNotContainsString($project->name, $html);
            $this->assertStringNotContainsString('Secret launch plan', $html);

            return true;
        });
    }

    public function test_a_queued_email_for_a_resent_invitation_is_not_sent(): void
    {
        Notification::fake([InvitationNotification::class]);
        $admin = User::factory()->admin()->create();
        $invitation = app(InviteUser::class)->handle($admin, 'sam@example.com', UserType::Subcontractor, null, []);
        $firstToken = $this->invitationTokenSentTo('sam@example.com');

        app(ResendInvitation::class)->handle($admin, $invitation);
        $secondToken = $this->invitationTokenSentTo('sam@example.com');

        $staleEmail = new InvitationNotification($invitation, $firstToken, $admin);
        $currentEmail = new InvitationNotification($invitation, $secondToken, $admin);
        $this->assertFalse($staleEmail->shouldSend(new AnonymousNotifiable, 'mail'));
        $this->assertTrue($currentEmail->shouldSend(new AnonymousNotifiable, 'mail'));
    }
}
