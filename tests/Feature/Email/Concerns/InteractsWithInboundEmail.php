<?php

namespace Tests\Feature\Email\Concerns;

use App\Actions\Email\ReplyAddress;
use App\Enums\Side;
use App\Jobs\ProcessInboundEmail;
use App\Models\InboundEmail;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

trait InteractsWithInboundEmail
{
    /**
     * A Postmark inbound payload from tests/Fixtures/postmark, with the given top-level fields replaced.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function postmarkFixture(string $name, array $overrides = []): array
    {
        $payload = json_decode((string) file_get_contents(base_path("tests/Fixtures/postmark/{$name}.json")), true);

        return array_replace($payload, $overrides);
    }

    /**
     * A reply from the sender to the recipient's signed address for the side of the task, with a fresh MessageID.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function replyPayload(User $recipient, Task $task, Side $side, ?string $from = null, string $fixture = 'inbound-reply', array $overrides = []): array
    {
        return $this->addressedPayload(app(ReplyAddress::class)->for($recipient, $task, $side), $from ?? $recipient->email, $fixture, $overrides);
    }

    /**
     * A reply from the sender to the given address, with a fresh MessageID.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function addressedPayload(string $address, string $from, string $fixture = 'inbound-reply', array $overrides = []): array
    {
        return $this->postmarkFixture($fixture, [
            'MessageID' => (string) Str::uuid(),
            'From' => $from,
            'FromFull' => ['Email' => $from, 'Name' => 'Reply Sender', 'MailboxHash' => ''],
            'To' => '"TeamPM" <'.$address.'>',
            'ToFull' => [['Email' => $address, 'Name' => 'TeamPM', 'MailboxHash' => '']],
            'OriginalRecipient' => $address,
            ...$overrides,
        ]);
    }

    /**
     * Store the payload the way the webhook does and run the processing job on it.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function processInbound(array $payload): InboundEmail
    {
        $path = 'inbound-emails/'.Str::ulid().'.json';
        Storage::disk(ProcessInboundEmail::PAYLOAD_DISK)->put($path, (string) json_encode($payload));

        $inboundEmail = InboundEmail::factory()->create([
            'postmark_message_id' => $payload['MessageID'],
            'from_email' => $payload['From'],
            'recipient' => $payload['OriginalRecipient'],
            'payload_path' => $path,
        ]);

        ProcessInboundEmail::dispatchSync($inboundEmail);

        return $inboundEmail->refresh();
    }

    /**
     * Post the payload to the webhook with the configured basic-auth credentials.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function postInbound(array $payload, ?string $username = 'postmark', ?string $password = 'inbound-secret'): TestResponse
    {
        $headers = $username === null ? [] : ['Authorization' => 'Basic '.base64_encode($username.':'.$password)];

        return $this->call(
            'POST',
            route('webhooks.postmark.inbound'),
            server: $this->transformHeadersToServerVars([...$headers, 'Content-Type' => 'application/json', 'Accept' => 'application/json']),
            content: (string) json_encode($payload),
        );
    }

    protected function configureInboundCredentials(string $username = 'postmark', string $password = 'inbound-secret'): void
    {
        config([
            'services.postmark.inbound.username' => $username,
            'services.postmark.inbound.password' => $password,
        ]);
    }
}
