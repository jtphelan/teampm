<?php

namespace Tests\Feature\Invitations\Concerns;

use App\Models\Invitation;
use App\Notifications\InvitationNotification;
use Database\Factories\InvitationFactory;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

trait InteractsWithInvitations
{
    /**
     * Create an invitation whose link carries the given plain token.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function invitationWithToken(string $plainToken, ?InvitationFactory $factory = null, array $attributes = []): Invitation
    {
        return ($factory ?? Invitation::factory())->create([...$attributes, 'token_hash' => hash('sha256', $plainToken)]);
    }

    /**
     * The plain token in the last invitation email sent to the address (Notification::fake() must be active).
     */
    protected function invitationTokenSentTo(string $email): string
    {
        $token = null;

        Notification::assertSentOnDemand(
            InvitationNotification::class,
            function (InvitationNotification $notification, array $channels, AnonymousNotifiable $notifiable) use ($email, &$token): bool {
                if (($notifiable->routes['mail'] ?? null) !== $email) {
                    return false;
                }

                $token = $notification->token;

                return true;
            },
        );

        $this->assertIsString($token);

        return $token;
    }
}
