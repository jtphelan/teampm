<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessInboundEmail;
use App\Models\InboundEmail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PostmarkInboundController extends Controller
{
    /**
     * Receive an inbound email from Postmark (basic auth is checked by VerifyPostmarkWebhook).
     *
     * The raw payload is stored on disk and recorded once per Postmark MessageID, so Postmark's retries never create a
     * second record; processing is queued. Duplicates and emails that are later rejected still get a 200, so Postmark
     * stops retrying. Only a failure to store the payload returns a 5xx, so Postmark tries again.
     *
     * @throws RuntimeException when the payload can't be stored
     */
    public function __invoke(Request $request): JsonResponse
    {
        $raw = $request->getContent();
        $payload = json_decode($raw, true);
        $messageId = is_array($payload) ? ($payload['MessageID'] ?? null) : null;

        if (! is_array($payload) || ! is_string($messageId) || trim($messageId) === '' || strlen($messageId) > 255) {
            return response()->json(['message' => 'The payload is not a Postmark inbound email.'], 422);
        }

        $disk = Storage::disk(ProcessInboundEmail::PAYLOAD_DISK);
        $path = 'inbound-emails/'.Str::ulid().'.json';

        if (! $disk->put($path, $raw)) {
            throw new RuntimeException('The inbound email payload could not be stored.');
        }

        try {
            $inboundEmail = InboundEmail::query()->createOrFirst(
                ['postmark_message_id' => $messageId],
                [
                    'message_id_header' => $this->header($payload, 'Message-ID'),
                    'from_email' => $this->limit($this->sender($payload)),
                    'recipient' => $this->limit($this->recipient($payload)),
                    'subject' => is_string($payload['Subject'] ?? null) ? $payload['Subject'] : null,
                    'payload_path' => $path,
                ],
            );
        } catch (Throwable $exception) {
            $disk->delete($path);

            throw $exception;
        }

        if (! $inboundEmail->wasRecentlyCreated) {
            $disk->delete($path);

            return response()->json(['status' => 'duplicate']);
        }

        ProcessInboundEmail::dispatch($inboundEmail);

        return response()->json(['status' => 'accepted']);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sender(array $payload): string
    {
        $from = is_array($payload['FromFull'] ?? null) ? ($payload['FromFull']['Email'] ?? null) : null;
        $from = is_string($from) && $from !== '' ? $from : ($payload['From'] ?? '');

        return is_string($from) ? trim($from) : '';
    }

    /**
     * The address the mail was delivered to: Postmark's OriginalRecipient, falling back to the To header.
     *
     * @param  array<string, mixed>  $payload
     */
    private function recipient(array $payload): string
    {
        foreach (['OriginalRecipient', 'To'] as $field) {
            if (is_string($payload[$field] ?? null) && trim($payload[$field]) !== '') {
                return trim($payload[$field]);
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function header(array $payload, string $name): ?string
    {
        foreach ((array) ($payload['Headers'] ?? []) as $header) {
            if (is_array($header) && is_string($header['Name'] ?? null) && strcasecmp($header['Name'], $name) === 0) {
                return is_string($header['Value'] ?? null) ? $header['Value'] : null;
            }
        }

        return null;
    }

    private function limit(string $value): string
    {
        return mb_substr($value, 0, 255);
    }
}
