<?php

namespace Tests\Feature\Notifications;

use App\Jobs\ProcessInboundEmail;
use App\Models\User;
use App\Notifications\InboundRejectedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InboundRejectedNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_is_sent_only_to_an_active_user_with_a_verified_email(): void
    {
        $notification = new InboundRejectedNotification(ProcessInboundEmail::REASON_SENDER_MISMATCH);

        $this->assertTrue($notification->shouldSend(User::factory()->client()->create(), 'mail'));
        $this->assertFalse($notification->shouldSend(User::factory()->client()->unverified()->create(), 'mail'));
        $this->assertFalse($notification->shouldSend(User::factory()->client()->deactivated()->create(), 'mail'));
    }
}
