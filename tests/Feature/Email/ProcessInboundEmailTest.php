<?php

namespace Tests\Feature\Email;

use App\Actions\Email\ReplyAddress;
use App\Enums\AttachmentAudience;
use App\Enums\CommentSource;
use App\Enums\InboundEmailStatus;
use App\Enums\Side;
use App\Enums\UserType;
use App\Jobs\ProcessInboundEmail;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Notifications\CommentPostedNotification;
use App\Notifications\InboundRejectedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Email\Concerns\InteractsWithInboundEmail;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class ProcessInboundEmailTest extends TestCase
{
    use InteractsWithActions, InteractsWithInboundEmail, InteractsWithPolicies, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.postmark.reply.domain' => 'reply.teampm.test',
            'services.postmark.reply.current_key_version' => 1,
            'services.postmark.reply.keys' => [1 => 'inbound-test-key'],
            'services.postmark.inbound.max_attachment_bytes' => 1024,
        ]);
    }

    public function test_a_reply_from_the_recipient_posts_an_email_comment_on_the_address_side(): void
    {
        Storage::fake('local');
        Notification::fake();
        $owner = User::factory()->admin()->create();
        $project = Project::factory()->create(['owner_id' => $owner->id]);
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);

        $inboundEmail = $this->processInbound($this->replyPayload($client, $task, Side::Client));

        $comment = Comment::query()->sole();
        $this->assertSame($task->id, $comment->task_id);
        $this->assertSame($client->id, $comment->author_id);
        $this->assertSame(Side::Client, $comment->side);
        $this->assertSame(CommentSource::Email, $comment->source);
        $this->assertSame($inboundEmail->id, $comment->inbound_email_id);
        $this->assertSame('<p>Sounds good, thanks!<br />'."\n".'We will send the photos on Friday.</p>', $comment->body);
        $this->assertSame([$owner->id], $comment->recipients()->pluck('users.id')->all());

        $this->assertSame(InboundEmailStatus::Processed, $inboundEmail->status);
        $this->assertNull($inboundEmail->rejection_reason);
        $this->assertNotNull($inboundEmail->processed_at);
        $this->assertSame($client->id, $inboundEmail->user_id);
        $this->assertSame($task->id, $inboundEmail->task_id);
        Storage::disk('local')->assertMissing($inboundEmail->payload_path);

        Notification::assertSentTo($owner, CommentPostedNotification::class);
        Notification::assertNotSentTo($client, InboundRejectedNotification::class);
    }

    public function test_falls_back_to_the_text_body_cut_at_the_reply_marker(): void
    {
        Storage::fake('local');
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $sub = $this->userOfType(UserType::Subcontractor, $project);

        $this->processInbound($this->replyPayload($sub, $task, Side::Subcontractor, overrides: ['StrippedTextReply' => '']));

        $this->assertSame('<p>Sounds good, thanks!<br />'."\n".'We will send the photos on Friday.</p>', Comment::query()->sole()->body);
    }

    public function test_never_ingests_the_html_body_and_stores_the_text_escaped(): void
    {
        Storage::fake('local');
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);

        $this->processInbound($this->replyPayload($client, $task, Side::Client, overrides: [
            'StrippedTextReply' => 'Use <b>bold</b> & keep it',
            'HtmlBody' => '<p>HTML-ONLY-CANARY</p><script>alert(1)</script>',
        ]));

        $comment = Comment::query()->sole();
        $this->assertSame('<p>Use &lt;b&gt;bold&lt;/b&gt; &amp; keep it</p>', $comment->body);
        $this->assertSame('Use <b>bold</b> & keep it', $comment->body_text);
        $this->assertStringNotContainsString('HTML-ONLY-CANARY', $comment->body.$comment->body_text);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function automaticMail(): array
    {
        return [
            'Auto-Submitted' => [['header' => ['Auto-Submitted', 'auto-replied']]],
            'Auto-Submitted with parameters' => [['header' => ['Auto-Submitted', 'auto-generated; owner-email="x@example.com"']]],
            'X-Autoreply' => [['header' => ['X-Autoreply', 'yes']]],
            'X-Autorespond' => [['header' => ['X-Autorespond', 'Out of office']]],
            'Precedence bulk' => [['header' => ['Precedence', 'bulk']]],
            'Precedence list' => [['header' => ['Precedence', 'list']]],
            'Precedence junk' => [['header' => ['Precedence', 'junk']]],
            'Precedence auto_reply' => [['header' => ['Precedence', 'auto_reply']]],
            'sent from the app address' => [['from' => 'app']],
            'sent from the reply domain' => [['from' => 'reply-domain']],
        ];
    }

    /**
     * @param  array{header?: array{string, string}, from?: string}  $case
     */
    #[DataProvider('automaticMail')]
    public function test_ignores_auto_replies_bulk_mail_and_loops(array $case): void
    {
        Storage::fake('local');
        Notification::fake();
        config(['mail.from.address' => 'notifications@teampm.test']);
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $payload = $this->replyPayload($client, $task, Side::Client, from: match ($case['from'] ?? null) {
            'app' => 'Notifications@TeamPM.test',
            'reply-domain' => 'someone@reply.teampm.test',
            default => null,
        });

        if (isset($case['header'])) {
            $payload['Headers'][] = ['Name' => $case['header'][0], 'Value' => $case['header'][1]];
        }

        $inboundEmail = $this->processInbound($payload);

        $this->assertSame(InboundEmailStatus::Ignored, $inboundEmail->status);
        $this->assertSame(ProcessInboundEmail::REASON_AUTO_REPLY, $inboundEmail->rejection_reason);
        $this->assertDatabaseCount('comments', 0);
        Notification::assertNothingSent();
    }

    public function test_ignores_the_auto_reply_fixture_but_processes_auto_submitted_no(): void
    {
        Storage::fake('local');
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $autoReply = $this->replyPayload($client, $task, Side::Client, fixture: 'inbound-auto-reply');
        $manual = $this->replyPayload($client, $task, Side::Client);
        $manual['Headers'][] = ['Name' => 'Auto-Submitted', 'Value' => 'no'];

        $ignored = $this->processInbound($autoReply);
        $processed = $this->processInbound($manual);

        $this->assertSame(InboundEmailStatus::Ignored, $ignored->status);
        $this->assertSame(InboundEmailStatus::Processed, $processed->status);
        $this->assertDatabaseCount('comments', 1);
    }

    public function test_a_from_mismatch_is_rejected_and_only_the_registered_address_is_told(): void
    {
        Storage::fake('local');
        Notification::fake();
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);

        $inboundEmail = $this->processInbound($this->replyPayload($client, $task, Side::Client, from: 'forwarded@example.org'));

        $this->assertSame(InboundEmailStatus::Rejected, $inboundEmail->status);
        $this->assertSame(ProcessInboundEmail::REASON_SENDER_MISMATCH, $inboundEmail->rejection_reason);
        $this->assertDatabaseCount('comments', 0);
        Storage::disk('local')->assertMissing($inboundEmail->payload_path);

        Notification::assertCount(1);
        Notification::assertSentTo(
            $client,
            InboundRejectedNotification::class,
            function (InboundRejectedNotification $notification, array $channels, User $notifiable) use ($client, $task): bool {
                $mail = $notification->toMail($notifiable)->render();

                return $channels === ['mail']
                    && $notifiable->routeNotificationFor('mail') === $client->email
                    && ! str_contains((string) $mail, $task->title);
            },
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function sameMailboxSenders(): array
    {
        return [
            'plus-address account, reply from the mailbox' => ['alex+requests@example.com', 'alex@example.com'],
            'plain account, reply from a plus address' => ['alex@example.com', 'Alex+Work@Example.com'],
            'two tags on one mailbox' => ['alex+98@example.com', 'alex+99@example.com'],
        ];
    }

    #[DataProvider('sameMailboxSenders')]
    public function test_a_reply_from_the_same_mailbox_with_or_without_a_plus_tag_is_posted(string $accountEmail, string $from): void
    {
        Storage::fake('local');
        Notification::fake();
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $client->forceFill(['email' => $accountEmail])->save();

        $inboundEmail = $this->processInbound($this->replyPayload($client, $task, Side::Client, from: $from));

        $this->assertSame(InboundEmailStatus::Processed, $inboundEmail->status);
        $this->assertSame($client->id, Comment::query()->sole()->author_id);
        Notification::assertNotSentTo($client, InboundRejectedNotification::class);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function otherMailboxSenders(): array
    {
        return [
            'another person on the domain' => ['alex+requests@example.com', 'alexa@example.com'],
            'the same name on another domain' => ['alex+requests@example.com', 'alex@example.org'],
            'a tag on another mailbox' => ['alex@example.com', 'sam+alex@example.com'],
        ];
    }

    #[DataProvider('otherMailboxSenders')]
    public function test_a_reply_from_another_mailbox_is_still_rejected(string $accountEmail, string $from): void
    {
        Storage::fake('local');
        Notification::fake();
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $client->forceFill(['email' => $accountEmail])->save();

        $inboundEmail = $this->processInbound($this->replyPayload($client, $task, Side::Client, from: $from));

        $this->assertSame(InboundEmailStatus::Rejected, $inboundEmail->status);
        $this->assertSame(ProcessInboundEmail::REASON_SENDER_MISMATCH, $inboundEmail->rejection_reason);
        $this->assertDatabaseCount('comments', 0);
    }

    public function test_rejection_notices_are_sent_at_most_once_an_hour_per_user(): void
    {
        Storage::fake('local');
        Notification::fake();
        $this->freezeTime();
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);

        $this->processInbound($this->replyPayload($client, $task, Side::Client, from: 'forwarded@example.org'));
        $this->processInbound($this->replyPayload($client, $task, Side::Client, from: 'forwarded@example.org'));
        $this->travel(61)->minutes();
        $this->processInbound($this->replyPayload($client, $task, Side::Client, from: 'forwarded@example.org'));

        Notification::assertSentToTimes($client, InboundRejectedNotification::class, 2);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function silentRejections(): array
    {
        return [
            'no reply address' => ['none', ProcessInboundEmail::REASON_NO_REPLY_ADDRESS],
            'unknown user' => ['unknown-user', ProcessInboundEmail::REASON_UNKNOWN_USER],
            'deactivated user' => ['deactivated', ProcessInboundEmail::REASON_UNKNOWN_USER],
            'tampered mac' => ['tampered', ProcessInboundEmail::REASON_INVALID_SIGNATURE],
            'bumped reply token version' => ['bumped', ProcessInboundEmail::REASON_INVALID_SIGNATURE],
        ];
    }

    #[DataProvider('silentRejections')]
    public function test_unknown_senders_and_bad_signatures_are_rejected_silently(string $case, string $reason): void
    {
        Storage::fake('local');
        Notification::fake();
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $address = app(ReplyAddress::class)->for($client, $task, Side::Client);
        [$localPart] = explode('@', $address);

        $address = match ($case) {
            'none' => 'hello@teampm.test',
            'unknown-user' => sprintf('%d_%d_c_%d_1%s@reply.teampm.test', $project->id, $task->id, $client->id + 100, str_repeat('a', 20)),
            'tampered' => substr($localPart, 0, -1).(str_ends_with($localPart, '0') ? '1' : '0').'@reply.teampm.test',
            default => $address,
        };

        if ($case === 'deactivated') {
            $client->forceFill(['deactivated_at' => now()])->save();
        } elseif ($case === 'bumped') {
            $client->forceFill(['reply_token_version' => 2])->save();
        }

        $inboundEmail = $this->processInbound($this->addressedPayload($address, $client->email));

        $this->assertSame(InboundEmailStatus::Rejected, $inboundEmail->status);
        $this->assertSame($reason, $inboundEmail->rejection_reason);
        $this->assertNull($inboundEmail->user_id);
        $this->assertDatabaseCount('comments', 0);
        Notification::assertNothingSent();
    }

    public function test_a_reply_from_a_user_whose_email_is_unverified_is_rejected_silently(): void
    {
        Storage::fake('local');
        Notification::fake();
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $client->forceFill(['email_verified_at' => null])->save();

        $inboundEmail = $this->processInbound($this->replyPayload($client, $task, Side::Client));

        $this->assertSame(InboundEmailStatus::Rejected, $inboundEmail->status);
        $this->assertSame(ProcessInboundEmail::REASON_UNVERIFIED_EMAIL, $inboundEmail->rejection_reason);
        $this->assertSame($client->id, $inboundEmail->user_id);
        $this->assertDatabaseCount('comments', 0);
        Notification::assertNothingSent();
    }

    /**
     * Authentication headers as Postmark's inbound server would add them, for a sender at acme.test.
     *
     * @return array<string, array{bool, list<array{string, string}>}>
     */
    public static function authenticatedSenders(): array
    {
        return [
            'no authentication headers' => [false, []],
            'Received-SPF pass' => [false, [['Received-SPF', 'Pass (sender SPF authorized) identity=mailfrom; envelope-from="pat@acme.test"']]],
            'Received-SPF neutral' => [false, [['Received-SPF', 'Neutral (acme.test: 203.0.113.25 is neither permitted nor denied)']]],
            'spf fail with a dkim pass, as when forwarded' => [false, [['Authentication-Results', 'inbound.postmarkapp.com; spf=fail (not permitted) smtp.mailfrom=acme.test; dkim=pass header.d=acme.test header.s=s1']]],
            'an unaligned dkim pass and no failure' => [false, [['Authentication-Results', 'inbound.postmarkapp.com; dkim=pass header.d=mailer.example.net; spf=pass smtp.mailfrom=mailer.example.net']]],
            'Authentication-Results pass despite a Received-SPF softfail' => [false, [
                ['Authentication-Results', 'inbound.postmarkapp.com; spf=pass smtp.mailfrom=acme.test'],
                ['Received-SPF', 'SoftFail (acme.test: domain transitioning)'],
            ]],
            'strict: dmarc pass' => [true, [['Authentication-Results', 'inbound.postmarkapp.com; spf=pass smtp.mailfrom=acme.test; dkim=pass header.d=acme.test; dmarc=pass (p=REJECT) header.from=acme.test']]],
            'strict: dkim pass aligned by header.d' => [true, [['Authentication-Results', 'inbound.postmarkapp.com; dkim=pass (2048-bit key; secure) header.d=ACME.test header.s=s1; spf=none']]],
            'strict: dkim pass aligned by header.i' => [true, [['Authentication-Results', 'inbound.postmarkapp.com; dkim=pass header.i=@acme.test header.s=s1']]],
            'strict: dkim pass from a subdomain' => [true, [['Authentication-Results', 'inbound.postmarkapp.com; dkim=pass header.d=mail.acme.test']]],
        ];
    }

    /**
     * @param  list<array{string, string}>  $headers
     */
    #[DataProvider('authenticatedSenders')]
    public function test_accepts_a_reply_whose_sender_authentication_reports_no_failure(bool $requiresPass, array $headers): void
    {
        Storage::fake('local');
        config(['services.postmark.inbound.require_sender_authentication' => $requiresPass]);
        [$client, $task] = $this->acmeClientAndTask();

        $inboundEmail = $this->processInbound($this->withAuthenticationHeaders($this->replyPayload($client, $task, Side::Client), $headers));

        $this->assertSame(InboundEmailStatus::Processed, $inboundEmail->status);
        $this->assertDatabaseCount('comments', 1);
    }

    /**
     * @return array<string, array{bool, list<array{string, string}>}>
     */
    public static function unauthenticatedSenders(): array
    {
        return [
            'dmarc fail' => [false, [['Authentication-Results', 'inbound.postmarkapp.com; dkim=none (message not signed); spf=pass smtp.mailfrom=bounce.example.net; dmarc=fail (p=REJECT) header.from=acme.test']]],
            'dkim fail without a dkim pass' => [false, [['Authentication-Results', 'inbound.postmarkapp.com; dkim=fail (bad signature) header.d=acme.test; spf=neutral smtp.mailfrom=acme.test']]],
            'spf fail without a dkim pass' => [false, [['Authentication-Results', 'inbound.postmarkapp.com; spf=fail smtp.mailfrom=acme.test; dkim=none']]],
            'Received-SPF fail' => [false, [['Received-SPF', 'Fail (acme.test: domain does not designate 203.0.113.99 as permitted sender)']]],
            'Received-SPF softfail' => [false, [['Received-SPF', 'SoftFail (acme.test: domain transitioning)']]],
            'a forged pass below the receiving server\'s failure' => [false, [
                ['Authentication-Results', 'inbound.postmarkapp.com; dmarc=fail header.from=acme.test'],
                ['Authentication-Results', 'mx.acme.test; dmarc=pass header.from=acme.test'],
            ]],
            'strict: no Authentication-Results header' => [true, [['Received-SPF', 'Pass (sender SPF authorized) identity=mailfrom']]],
            'strict: spf pass only' => [true, [['Authentication-Results', 'inbound.postmarkapp.com; spf=pass smtp.mailfrom=acme.test; dkim=none']]],
            'strict: unaligned dkim pass' => [true, [['Authentication-Results', 'inbound.postmarkapp.com; dkim=pass header.d=acme.test.example.net; spf=pass smtp.mailfrom=example.net']]],
            'strict: dmarc fail' => [true, [['Authentication-Results', 'inbound.postmarkapp.com; dkim=pass header.d=acme.test; dmarc=fail header.from=acme.test']]],
        ];
    }

    /**
     * @param  list<array{string, string}>  $headers
     */
    #[DataProvider('unauthenticatedSenders')]
    public function test_rejects_a_reply_failing_sender_authentication_without_a_notice(bool $requiresPass, array $headers): void
    {
        Storage::fake('local');
        Notification::fake();
        config(['services.postmark.inbound.require_sender_authentication' => $requiresPass]);
        [$client, $task] = $this->acmeClientAndTask();

        $inboundEmail = $this->processInbound($this->withAuthenticationHeaders($this->replyPayload($client, $task, Side::Client), $headers));

        $this->assertSame(InboundEmailStatus::Rejected, $inboundEmail->status);
        $this->assertSame(ProcessInboundEmail::REASON_SENDER_NOT_AUTHENTICATED, $inboundEmail->rejection_reason);
        $this->assertDatabaseCount('comments', 0);
        Notification::assertNothingSent();
    }

    public function test_rejects_replies_past_the_hourly_limit_per_task_without_a_notice(): void
    {
        Storage::fake('local');
        Notification::fake();
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $otherTask = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);

        foreach (range(1, ProcessInboundEmail::MAX_REPLIES_PER_TASK_PER_HOUR) as $reply) {
            $this->assertSame(InboundEmailStatus::Processed, $this->processInbound($this->replyPayload($client, $task, Side::Client))->status);
        }

        $limited = $this->processInbound($this->replyPayload($client, $task, Side::Client));
        $onAnotherTask = $this->processInbound($this->replyPayload($client, $otherTask, Side::Client));

        $this->assertSame(InboundEmailStatus::Rejected, $limited->status);
        $this->assertSame(ProcessInboundEmail::REASON_RATE_LIMITED, $limited->rejection_reason);
        $this->assertSame(InboundEmailStatus::Processed, $onAnotherTask->status);
        $this->assertSame(ProcessInboundEmail::MAX_REPLIES_PER_TASK_PER_HOUR, $task->comments()->count());
        Notification::assertNotSentTo($client, InboundRejectedNotification::class);
    }

    public function test_finds_the_reply_address_among_cc_recipients(): void
    {
        Storage::fake('local');
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $address = app(ReplyAddress::class)->for($client, $task, Side::Client);

        $inboundEmail = $this->processInbound($this->addressedPayload('colleague@example.com', $client->email, overrides: [
            'CcFull' => [['Email' => strtoupper($address), 'Name' => '', 'MailboxHash' => '']],
        ]));

        $this->assertSame(InboundEmailStatus::Processed, $inboundEmail->status);
    }

    public function test_a_client_replying_to_a_subcontractor_address_is_rejected(): void
    {
        Storage::fake('local');
        Notification::fake();
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);

        $inboundEmail = $this->processInbound($this->replyPayload($client, $task, Side::Subcontractor));

        $this->assertSame(InboundEmailStatus::Rejected, $inboundEmail->status);
        $this->assertSame(ProcessInboundEmail::REASON_SIDE_NOT_ALLOWED, $inboundEmail->rejection_reason);
        $this->assertDatabaseCount('comments', 0);
        Notification::assertSentTo($client, InboundRejectedNotification::class);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unavailableTasks(): array
    {
        return [
            'hidden from clients' => ['hidden'],
            'trashed' => ['trashed'],
            'no longer a member' => ['removed'],
        ];
    }

    #[DataProvider('unavailableTasks')]
    public function test_a_task_the_sender_can_no_longer_see_is_rejected(string $case): void
    {
        Storage::fake('local');
        Notification::fake();
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $payload = $this->replyPayload($client, $task, Side::Client);

        match ($case) {
            'hidden' => $task->forceFill(['hidden_from_clients' => true])->save(),
            'trashed' => $task->delete(),
            'removed' => $project->members()->detach($client),
        };
        $inboundEmail = $this->processInbound($payload);

        $this->assertSame(InboundEmailStatus::Rejected, $inboundEmail->status);
        $this->assertSame(ProcessInboundEmail::REASON_TASK_UNAVAILABLE, $inboundEmail->rejection_reason);
        $this->assertDatabaseCount('comments', 0);
        Notification::assertSentTo($client, InboundRejectedNotification::class);
    }

    public function test_stores_attachments_for_the_comment_side_and_skips_inline_images(): void
    {
        Storage::fake('local');
        Storage::fake('attachments');
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $sub = $this->userOfType(UserType::Subcontractor, $project);

        $this->processInbound($this->replyPayload($sub, $task, Side::Subcontractor, fixture: 'inbound-reply-with-attachments'));

        $comment = Comment::query()->sole();
        $attachment = Attachment::query()->sole();
        $this->assertSame(Side::Subcontractor, $comment->side);
        $this->assertSame($comment->id, $attachment->comment_id);
        $this->assertSame(AttachmentAudience::Subcontractor, $attachment->audience);
        $this->assertSame('brief.txt', $attachment->original_name);
        $this->assertSame($sub->id, $attachment->uploader_id);
        Storage::disk('attachments')->assertExists($attachment->path);
        $this->assertSame("Project brief, second draft.\n", Storage::disk('attachments')->get($attachment->path));
    }

    public function test_an_attachment_over_the_size_limit_rejects_the_reply(): void
    {
        Storage::fake('local');
        Storage::fake('attachments');
        Notification::fake();
        config(['services.postmark.inbound.max_attachment_bytes' => 10]);
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $sub = $this->userOfType(UserType::Subcontractor, $project);

        $inboundEmail = $this->processInbound($this->replyPayload($sub, $task, Side::Subcontractor, fixture: 'inbound-reply-with-attachments'));

        $this->assertSame(InboundEmailStatus::Rejected, $inboundEmail->status);
        $this->assertSame(ProcessInboundEmail::REASON_ATTACHMENT_TOO_LARGE, $inboundEmail->rejection_reason);
        $this->assertDatabaseCount('comments', 0);
        $this->assertDatabaseCount('attachments', 0);
        Notification::assertSentTo($sub, InboundRejectedNotification::class);
    }

    public function test_more_than_ten_attachments_rejects_the_reply(): void
    {
        Storage::fake('local');
        Storage::fake('attachments');
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $sub = $this->userOfType(UserType::Subcontractor, $project);
        $files = array_map(fn (int $number): array => [
            'Name' => "file-{$number}.txt",
            'Content' => base64_encode("file {$number}"),
            'ContentType' => 'text/plain',
            'ContentLength' => strlen("file {$number}"),
            'ContentID' => '',
        ], range(1, 11));

        $inboundEmail = $this->processInbound($this->replyPayload($sub, $task, Side::Subcontractor, overrides: ['Attachments' => $files]));

        $this->assertSame(ProcessInboundEmail::REASON_TOO_MANY_ATTACHMENTS, $inboundEmail->rejection_reason);
        $this->assertDatabaseCount('attachments', 0);
    }

    public function test_an_empty_reply_without_attachments_is_rejected_silently(): void
    {
        Storage::fake('local');
        Notification::fake();
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);

        $inboundEmail = $this->processInbound($this->replyPayload($client, $task, Side::Client, overrides: [
            'StrippedTextReply' => '',
            'TextBody' => "\n> — Reply above this line to comment —\n> Earlier message",
        ]));

        $this->assertSame(InboundEmailStatus::Rejected, $inboundEmail->status);
        $this->assertSame(ProcessInboundEmail::REASON_EMPTY, $inboundEmail->rejection_reason);
        $this->assertDatabaseCount('comments', 0);
        Notification::assertNothingSent();
    }

    public function test_an_email_that_was_already_processed_is_not_processed_again(): void
    {
        Storage::fake('local');
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $inboundEmail = $this->processInbound($this->replyPayload($client, $task, Side::Client));

        ProcessInboundEmail::dispatchSync($inboundEmail);

        $this->assertDatabaseCount('comments', 1);
        $this->assertSame(InboundEmailStatus::Processed, $inboundEmail->refresh()->status);
    }

    /**
     * A client of the project at acme.test, and a task they can reply on.
     *
     * @return array{User, Task}
     */
    private function acmeClientAndTask(): array
    {
        $project = Project::factory()->create();
        $client = $this->userOfType(UserType::Client, $project);
        $client->forceFill(['email' => 'pat@acme.test'])->save();

        return [$client, $this->taskIn($project)];
    }

    /**
     * Replace the payload's Received-SPF and Authentication-Results headers with the given ones, at the top as a
     * receiving server adds them.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<array{string, string}>  $headers
     * @return array<string, mixed>
     */
    private function withAuthenticationHeaders(array $payload, array $headers): array
    {
        $others = array_filter(
            $payload['Headers'],
            fn (array $header): bool => ! in_array(strtolower($header['Name']), ['received-spf', 'authentication-results'], true),
        );

        $payload['Headers'] = [
            ...array_map(fn (array $header): array => ['Name' => $header[0], 'Value' => $header[1]], $headers),
            ...array_values($others),
        ];

        return $payload;
    }
}
