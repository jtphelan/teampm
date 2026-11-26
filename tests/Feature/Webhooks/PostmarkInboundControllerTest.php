<?php

namespace Tests\Feature\Webhooks;

use App\Enums\InboundEmailStatus;
use App\Enums\Side;
use App\Enums\UserType;
use App\Jobs\ProcessInboundEmail;
use App\Models\InboundEmail;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Email\Concerns\InteractsWithInboundEmail;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class PostmarkInboundControllerTest extends TestCase
{
    use InteractsWithActions, InteractsWithInboundEmail, InteractsWithPolicies, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.postmark.reply.domain' => 'reply.teampm.test',
            'services.postmark.reply.current_key_version' => 1,
            'services.postmark.reply.keys' => [1 => 'webhook-test-key'],
        ]);
    }

    /**
     * @return array<string, array{string|null, string|null}>
     */
    public static function badCredentials(): array
    {
        return [
            'no credentials' => [null, null],
            'wrong password' => ['postmark', 'wrong-secret'],
            'wrong username' => ['someone', 'inbound-secret'],
        ];
    }

    #[DataProvider('badCredentials')]
    public function test_returns_401_without_the_configured_basic_auth_credentials(?string $username, ?string $password): void
    {
        Storage::fake('local');
        Queue::fake([ProcessInboundEmail::class]);
        $this->configureInboundCredentials();

        $response = $this->postInbound($this->postmarkFixture('inbound-reply'), $username, $password);

        $response->assertUnauthorized();
        $response->assertHeader('WWW-Authenticate');
        $this->assertDatabaseCount('inbound_emails', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        Queue::assertNothingPushed();
    }

    public function test_returns_401_for_every_request_when_credentials_are_not_configured(): void
    {
        Storage::fake('local');
        $this->configureInboundCredentials('', '');

        $response = $this->postInbound($this->postmarkFixture('inbound-reply'), '', '');

        $response->assertUnauthorized();
        $this->assertDatabaseCount('inbound_emails', 0);
    }

    public function test_stores_the_raw_payload_records_the_email_and_queues_processing(): void
    {
        Storage::fake('local');
        Queue::fake([ProcessInboundEmail::class]);
        $this->configureInboundCredentials();
        $payload = $this->postmarkFixture('inbound-reply');

        $response = $this->postInbound($payload);

        $response->assertOk()->assertExactJson(['status' => 'accepted']);
        $response->assertCookieMissing(config('session.cookie'));

        $inboundEmail = InboundEmail::query()->sole();
        $this->assertSame('73e6d360-66eb-11e1-8e72-a8904824019b', $inboundEmail->postmark_message_id);
        $this->assertSame('<CAGXpo2WKfxHWZ5UFYCR3H_J9SNMG+5AXUovfEFL6DjWBJSyZaA@mail.example.com>', $inboundEmail->message_id_header);
        $this->assertSame('sender@example.com', $inboundEmail->from_email);
        $this->assertSame('reply-address@reply.teampm.test', $inboundEmail->recipient);
        $this->assertSame('Re: [Website Redesign] Homepage wireframes', $inboundEmail->subject);
        $this->assertSame(InboundEmailStatus::Pending, $inboundEmail->status);
        $this->assertMatchesRegularExpression('#^inbound-emails/[0-9A-Z]{26}\.json$#', $inboundEmail->payload_path);
        $this->assertSame(json_encode($payload), Storage::disk('local')->get($inboundEmail->payload_path));

        Queue::assertPushed(ProcessInboundEmail::class, fn (ProcessInboundEmail $job): bool => $job->inboundEmail->is($inboundEmail));
    }

    public function test_a_retried_message_id_creates_one_inbound_email_and_one_comment(): void
    {
        Storage::fake('local');
        $this->configureInboundCredentials();
        $project = Project::factory()->create();
        $task = $this->taskIn($project);
        $client = $this->userOfType(UserType::Client, $project);
        $payload = $this->replyPayload($client, $task, Side::Client);

        $first = $this->postInbound($payload);
        $retry = $this->postInbound($payload);

        $first->assertOk()->assertExactJson(['status' => 'accepted']);
        $retry->assertOk()->assertExactJson(['status' => 'duplicate']);
        $this->assertDatabaseCount('inbound_emails', 1);
        $this->assertDatabaseCount('comments', 1);
        $this->assertSame(InboundEmailStatus::Processed, InboundEmail::query()->sole()->status);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_rejected_email_still_returns_200_so_postmark_stops_retrying(): void
    {
        Storage::fake('local');
        $this->configureInboundCredentials();

        $response = $this->postInbound($this->postmarkFixture('inbound-reply'));

        $response->assertOk();
        $this->assertSame(InboundEmailStatus::Rejected, InboundEmail::query()->sole()->status);
    }

    public function test_returns_422_for_a_payload_without_a_message_id(): void
    {
        Storage::fake('local');
        Queue::fake([ProcessInboundEmail::class]);
        $this->configureInboundCredentials();

        $response = $this->postInbound(['From' => 'sender@example.com']);

        $response->assertUnprocessable();
        $this->assertDatabaseCount('inbound_emails', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        Queue::assertNothingPushed();
    }

    public function test_the_route_is_outside_the_web_group_and_rate_limited(): void
    {
        $middleware = Route::getRoutes()->getByName('webhooks.postmark.inbound')?->gatherMiddleware() ?? [];

        $this->assertNotContains('web', $middleware);
        $this->assertContains('throttle:60,1', $middleware);
    }
}
