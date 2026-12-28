<?php

namespace App\Jobs;

use App\Actions\Attachments\StoreAttachment;
use App\Actions\Comments\NotifiableUsers;
use App\Actions\Comments\PostComment;
use App\Actions\Email\ExtractReplyText;
use App\Actions\Email\ParsedReplyAddress;
use App\Actions\Email\ReplyAddress;
use App\Enums\CommentSource;
use App\Enums\InboundEmailStatus;
use App\Models\Comment;
use App\Models\InboundEmail;
use App\Models\Task;
use App\Models\User;
use App\Notifications\InboundRejectedNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Turns a stored Postmark inbound payload into a comment, or records why it was ignored or rejected.
 *
 * Checks run in order: auto-replies and loops are ignored; then the reply address is found and parsed, its user must
 * exist and be active, the signature must verify, the user's email must be verified, the From address must be the
 * user's mailbox (ignoring case and a "+tag" sub-address) and pass the receiving server's sender authentication, the task must exist in the address's project and be
 * visible to them, they must be allowed to comment on the side, and they must not have posted too many emailed replies
 * on the task in the last hour. Only the text body is used, escaped. Unknown senders, bad signatures, unverified
 * addresses, failed sender authentication and rate-limited replies are dropped silently (no backscatter); a known user
 * who is turned away for another reason gets a notice at their registered address, at most once an hour.
 */
#[Tries(5)]
#[Backoff(10, 60, 300)]
#[UniqueFor(3600)]
#[DeleteWhenMissingModels]
class ProcessInboundEmail implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const string REASON_INVALID_PAYLOAD = 'invalid_payload';

    public const string REASON_AUTO_REPLY = 'auto_reply';

    public const string REASON_NO_REPLY_ADDRESS = 'no_reply_address';

    public const string REASON_UNKNOWN_USER = 'unknown_user';

    public const string REASON_INVALID_SIGNATURE = 'invalid_signature';

    public const string REASON_UNVERIFIED_EMAIL = 'unverified_email';

    public const string REASON_SENDER_MISMATCH = 'sender_mismatch';

    public const string REASON_SENDER_NOT_AUTHENTICATED = 'sender_not_authenticated';

    public const string REASON_TASK_UNAVAILABLE = 'task_unavailable';

    public const string REASON_SIDE_NOT_ALLOWED = 'side_not_allowed';

    public const string REASON_ATTACHMENT_TOO_LARGE = 'attachment_too_large';

    public const string REASON_TOO_MANY_ATTACHMENTS = 'too_many_attachments';

    public const string REASON_EMPTY = 'empty';

    public const string REASON_RATE_LIMITED = 'rate_limited';

    /**
     * The most files one reply may attach.
     */
    public const int MAX_ATTACHMENTS = 10;

    /**
     * The most emailed replies one user may post on one task per hour.
     */
    public const int MAX_REPLIES_PER_TASK_PER_HOUR = 20;

    /**
     * The disk the webhook stores payloads on.
     */
    public const string PAYLOAD_DISK = 'local';

    /**
     * The rejections a known, active sender is told about.
     */
    private const array NOTICE_REASONS = [
        self::REASON_SENDER_MISMATCH,
        self::REASON_TASK_UNAVAILABLE,
        self::REASON_SIDE_NOT_ALLOWED,
        self::REASON_ATTACHMENT_TOO_LARGE,
        self::REASON_TOO_MANY_ATTACHMENTS,
    ];

    /**
     * The Precedence header values that mark bulk or automatic mail.
     */
    private const array AUTOMATIC_PRECEDENCE = ['bulk', 'list', 'junk', 'auto_reply'];

    public function __construct(public InboundEmail $inboundEmail) {}

    public function uniqueId(): string
    {
        return (string) $this->inboundEmail->getKey();
    }

    /**
     * The largest attachment accepted, in bytes: the configured limit, never above what StoreAttachment accepts.
     */
    public static function maxAttachmentBytes(): int
    {
        $configured = (int) config('services.postmark.inbound.max_attachment_bytes');

        return $configured > 0 ? min($configured, StoreAttachment::MAX_BYTES) : StoreAttachment::MAX_BYTES;
    }

    public function handle(
        ReplyAddress $replyAddresses,
        ExtractReplyText $replyText,
        PostComment $postComment,
        NotifiableUsers $notifiableUsers,
    ): void {
        /** @var array{email: InboundEmail, notify: User|null}|null $outcome */
        $outcome = DB::transaction(function () use ($replyAddresses, $replyText, $postComment, $notifiableUsers): ?array {
            $email = InboundEmail::query()->whereKey($this->inboundEmail->getKey())->lockForUpdate()->first();

            if ($email === null || $email->status !== InboundEmailStatus::Pending) {
                return null;
            }

            return $this->process($email, $replyAddresses, $replyText, $postComment, $notifiableUsers);
        });

        if ($outcome === null) {
            return;
        }

        Storage::disk(self::PAYLOAD_DISK)->delete($outcome['email']->payload_path);

        if ($outcome['notify'] !== null) {
            $this->sendRejectionNotice($outcome['notify'], (string) $outcome['email']->rejection_reason);
        }
    }

    /**
     * @return array{email: InboundEmail, notify: User|null}
     */
    private function process(
        InboundEmail $email,
        ReplyAddress $replyAddresses,
        ExtractReplyText $replyText,
        PostComment $postComment,
        NotifiableUsers $notifiableUsers,
    ): array {
        $payload = $this->payload($email);

        if ($payload === null) {
            return $this->finish($email, InboundEmailStatus::Rejected, self::REASON_INVALID_PAYLOAD);
        }

        if ($this->isAutomatic($payload)) {
            return $this->finish($email, InboundEmailStatus::Ignored, self::REASON_AUTO_REPLY);
        }

        $address = $this->replyAddress($payload, $replyAddresses);

        if ($address === null) {
            return $this->finish($email, InboundEmailStatus::Rejected, self::REASON_NO_REPLY_ADDRESS);
        }

        $user = User::query()->find($address->userId);

        if ($user === null || ! $user->isActive()) {
            return $this->finish($email, InboundEmailStatus::Rejected, self::REASON_UNKNOWN_USER);
        }

        if (! $replyAddresses->verify($address, $user)) {
            return $this->finish($email, InboundEmailStatus::Rejected, self::REASON_INVALID_SIGNATURE);
        }

        $email->user()->associate($user);

        if (! $user->hasVerifiedEmail()) {
            return $this->finish($email, InboundEmailStatus::Rejected, self::REASON_UNVERIFIED_EMAIL);
        }

        if (! $this->isFromUsersMailbox($this->sender($payload), $user)) {
            return $this->finish($email, InboundEmailStatus::Rejected, self::REASON_SENDER_MISMATCH, $user);
        }

        if (! $this->isSenderAuthenticated($payload)) {
            return $this->finish($email, InboundEmailStatus::Rejected, self::REASON_SENDER_NOT_AUTHENTICATED);
        }

        $task = Task::query()->withTrashed()->find($address->taskId);

        if ($task === null || $task->trashed() || (int) $task->project_id !== $address->projectId || Gate::forUser($user)->denies('view', $task)) {
            return $this->finish($email, InboundEmailStatus::Rejected, self::REASON_TASK_UNAVAILABLE, $user);
        }

        $email->task()->associate($task);

        if (Gate::forUser($user)->denies('create', [Comment::class, $task, $address->side])) {
            return $this->finish($email, InboundEmailStatus::Rejected, self::REASON_SIDE_NOT_ALLOWED, $user);
        }

        $rateLimitKey = 'inbound-email-replies:'.$user->getKey().':'.$task->getKey();

        if (RateLimiter::tooManyAttempts($rateLimitKey, self::MAX_REPLIES_PER_TASK_PER_HOUR)) {
            return $this->finish($email, InboundEmailStatus::Rejected, self::REASON_RATE_LIMITED);
        }

        $files = $this->attachments($payload);

        if (is_string($files)) {
            return $this->finish($email, InboundEmailStatus::Rejected, $files, $user);
        }

        $text = $replyText->handle($payload);

        if ($text === '' && $files === []) {
            return $this->finish($email, InboundEmailStatus::Rejected, self::REASON_EMPTY);
        }

        try {
            $postComment->handle(
                author: $user,
                task: $task,
                side: $address->side,
                html: $replyText->toHtml($text),
                notifyUserIds: $notifiableUsers->defaultsFor($task, $address->side, $user)->modelKeys(),
                files: $files,
                source: CommentSource::Email,
                inboundEmail: $email,
            );
        } catch (AuthorizationException) {
            return $this->finish($email, InboundEmailStatus::Rejected, self::REASON_SIDE_NOT_ALLOWED, $user);
        } catch (ValidationException $exception) {
            return $this->finish($email, InboundEmailStatus::Rejected, array_key_exists('files', $exception->errors())
                ? self::REASON_ATTACHMENT_TOO_LARGE
                : self::REASON_EMPTY, $user);
        }

        RateLimiter::hit($rateLimitKey, 3600);

        return $this->finish($email, InboundEmailStatus::Processed);
    }

    /**
     * Record the outcome. A rejected known sender is returned for a notice only for the reasons they're told about.
     *
     * @return array{email: InboundEmail, notify: User|null}
     */
    private function finish(InboundEmail $email, InboundEmailStatus $status, ?string $reason = null, ?User $sender = null): array
    {
        $email->forceFill([
            'status' => $status,
            'rejection_reason' => $reason,
            'processed_at' => now(),
        ])->save();

        $notify = $status === InboundEmailStatus::Rejected && in_array($reason, self::NOTICE_REASONS, true) ? $sender : null;

        return ['email' => $email, 'notify' => $notify];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function payload(InboundEmail $email): ?array
    {
        $json = Storage::disk(self::PAYLOAD_DISK)->get($email->payload_path);
        $payload = is_string($json) ? json_decode($json, true) : null;

        return is_array($payload) ? $payload : null;
    }

    /**
     * Auto-replies, bulk mail and mail from TeamPM itself (a loop) are never turned into comments.
     *
     * @param  array<string, mixed>  $payload
     */
    private function isAutomatic(array $payload): bool
    {
        $headers = $this->headers($payload);

        foreach ($headers['auto-submitted'] ?? [] as $value) {
            if (Str::lower(trim(Str::before($value, ';'))) !== 'no') {
                return true;
            }
        }

        if (isset($headers['x-autoreply']) || isset($headers['x-autorespond'])) {
            return true;
        }

        foreach ($headers['precedence'] ?? [] as $value) {
            if (in_array(Str::lower(trim($value)), self::AUTOMATIC_PRECEDENCE, true)) {
                return true;
            }
        }

        $sender = Str::lower($this->sender($payload));
        $replyDomain = Str::lower((string) config('services.postmark.reply.domain'));

        return $sender === Str::lower((string) config('mail.from.address'))
            || ($replyDomain !== '' && Str::endsWith($sender, '@'.$replyDomain));
    }

    /**
     * The payload's headers by lowercased name.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, list<string>>
     */
    private function headers(array $payload): array
    {
        $headers = [];

        foreach ((array) ($payload['Headers'] ?? []) as $header) {
            if (is_array($header) && is_string($header['Name'] ?? null)) {
                $headers[Str::lower(trim($header['Name']))][] = is_scalar($header['Value'] ?? null) ? (string) $header['Value'] : '';
            }
        }

        return $headers;
    }

    /**
     * Whether the receiving mail server's sender authentication vouches for the From address.
     *
     * The verdict is read from the payload's Headers: the topmost Authentication-Results header (RFC 8601), which the
     * receiving server prepends above any copies already in the message, or, when there is none, the topmost
     * Received-SPF header (RFC 7208). An explicit failure always rejects: dmarc=fail, or dkim=fail or spf=fail without
     * any dkim=pass, or, with no Authentication-Results header, a Received-SPF result of Fail or SoftFail.
     *
     * With services.postmark.inbound.require_sender_authentication off (the default) everything else is accepted. With
     * it on, the reply also needs dmarc=pass or a dkim=pass whose signing domain (header.d, or the domain of header.i)
     * is aligned with the From domain, so a reply without an Authentication-Results header is rejected.
     *
     * Postmark's exact inbound headers have to be confirmed against a real inbound email in production (the Headers
     * array of the message's JSON in Postmark's inbound activity) before relying on this: whether its servers add their
     * own Authentication-Results header and which results it carries. Only turn the strict mode on once that header is
     * known to be Postmark's own, because a sender can put any header in the message they send.
     *
     * @param  array<string, mixed>  $payload
     */
    private function isSenderAuthenticated(array $payload): bool
    {
        $headers = $this->headers($payload);
        $requiresPass = (bool) config('services.postmark.inbound.require_sender_authentication');
        $authenticationResults = $headers['authentication-results'][0] ?? null;

        if ($authenticationResults === null) {
            $receivedSpf = Str::lower(trim($headers['received-spf'][0] ?? ''));

            return ! Str::startsWith($receivedSpf, ['fail', 'softfail']) && ! $requiresPass;
        }

        $results = collect($this->authenticationResults($authenticationResults));
        $reports = fn (string $method, string $result): bool => $results->contains(
            fn (array $entry): bool => $entry['method'] === $method && $entry['result'] === $result,
        );

        if ($reports('dmarc', 'fail') || (! $reports('dkim', 'pass') && ($reports('dkim', 'fail') || $reports('spf', 'fail')))) {
            return false;
        }

        if (! $requiresPass || $reports('dmarc', 'pass')) {
            return true;
        }

        $fromDomain = Str::lower(Str::afterLast($this->sender($payload), '@'));

        return $results->contains(fn (array $entry): bool => $entry['method'] === 'dkim'
            && $entry['result'] === 'pass'
            && $this->isAlignedDomain($entry['domain'], $fromDomain));
    }

    /**
     * The method results ("dkim=pass header.d=example.com") of an Authentication-Results header value, with each
     * result's signing domain. Comments in parentheses are dropped, and segments without a result (the authserv-id)
     * are skipped.
     *
     * @return list<array{method: string, result: string, domain: string}>
     */
    private function authenticationResults(string $header): array
    {
        do {
            $header = (string) preg_replace('/\([^()]*\)/', ' ', $header, -1, $replaced);
        } while ($replaced > 0);

        $results = [];

        foreach (explode(';', Str::lower($header)) as $segment) {
            if (preg_match('/^\s*([a-z0-9_.-]+)\s*=\s*([a-z]+)/', $segment, $result) !== 1) {
                continue;
            }

            preg_match('/\bheader\.d\s*=\s*([a-z0-9_.-]+)/', $segment, $signingDomain);
            preg_match('/\bheader\.i\s*=\s*\S*@([a-z0-9_.-]+)/', $segment, $signingIdentity);

            $results[] = [
                'method' => $result[1],
                'result' => $result[2],
                'domain' => $signingDomain[1] ?? $signingIdentity[1] ?? '',
            ];
        }

        return $results;
    }

    /**
     * Relaxed DMARC alignment, approximated without the public suffix list: the domains are equal, or one is a
     * subdomain of the other.
     */
    private function isAlignedDomain(string $signingDomain, string $fromDomain): bool
    {
        $signingDomain = trim($signingDomain, '.');

        if ($signingDomain === '' || $fromDomain === '') {
            return false;
        }

        return $signingDomain === $fromDomain
            || Str::endsWith($fromDomain, '.'.$signingDomain)
            || Str::endsWith($signingDomain, '.'.$fromDomain);
    }

    /**
     * The first reply address among the original recipient and the To, Cc and Bcc addresses.
     *
     * @param  array<string, mixed>  $payload
     */
    private function replyAddress(array $payload, ReplyAddress $replyAddresses): ?ParsedReplyAddress
    {
        $candidates = [$payload['OriginalRecipient'] ?? null];

        foreach (['ToFull', 'CcFull', 'BccFull'] as $field) {
            foreach ((array) ($payload[$field] ?? []) as $recipient) {
                $candidates[] = is_array($recipient) ? ($recipient['Email'] ?? null) : null;
            }
        }

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && ($address = $replyAddresses->parse($candidate)) !== null) {
                return $address;
            }
        }

        return null;
    }

    /**
     * The sender's address, from FromFull, falling back to From.
     *
     * @param  array<string, mixed>  $payload
     */
    private function sender(array $payload): string
    {
        $from = is_array($payload['FromFull'] ?? null) ? ($payload['FromFull']['Email'] ?? null) : null;
        $from = is_string($from) && $from !== '' ? $from : ($payload['From'] ?? '');

        return trim(is_string($from) ? $from : '');
    }

    /**
     * Whether the From address is the user's mailbox. Case is ignored, and so is a "+tag" sub-address on either side:
     * mail to alex+requests@example.com is delivered to alex@example.com, and mail apps reply from the mailbox's own
     * address, so someone who signed up with a plus address answers from the plain one.
     */
    private function isFromUsersMailbox(string $sender, User $user): bool
    {
        $mailbox = $this->mailbox($sender);

        return $mailbox !== null && $mailbox === $this->mailbox($user->email);
    }

    /**
     * The address lowercased, without a "+tag" after its local part: Alex+Requests@Example.com is alex@example.com.
     * Null when it isn't an address.
     */
    private function mailbox(string $address): ?string
    {
        $address = Str::lower(trim($address));
        $localPart = Str::beforeLast($address, '@');
        $domain = Str::afterLast($address, '@');

        if (! str_contains($address, '@') || $localPart === '' || $domain === '') {
            return null;
        }

        $untagged = Str::before($localPart, '+');

        return ($untagged === '' ? $localPart : $untagged).'@'.$domain;
    }

    /**
     * The reply's files, decoded. Inline images referenced from the HTML body (signatures, pasted logos) and empty or
     * undecodable parts are skipped. Returns a rejection reason when a file is too large or there are too many.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{name: string, contents: string}>|string
     */
    private function attachments(array $payload): array|string
    {
        $htmlBody = Str::lower(is_string($payload['HtmlBody'] ?? null) ? $payload['HtmlBody'] : '');
        $maxBytes = self::maxAttachmentBytes();
        $files = [];

        foreach ((array) ($payload['Attachments'] ?? []) as $attachment) {
            if (! is_array($attachment)) {
                continue;
            }

            $contentId = Str::lower(trim(is_string($attachment['ContentID'] ?? null) ? $attachment['ContentID'] : '', " <>\t\n\r"));

            if ($contentId !== '' && Str::contains($htmlBody, 'cid:'.$contentId)) {
                continue;
            }

            if ((int) ($attachment['ContentLength'] ?? 0) > $maxBytes) {
                return self::REASON_ATTACHMENT_TOO_LARGE;
            }

            $contents = base64_decode(is_string($attachment['Content'] ?? null) ? $attachment['Content'] : '', true);

            if ($contents === false || $contents === '') {
                continue;
            }

            if (strlen($contents) > $maxBytes) {
                return self::REASON_ATTACHMENT_TOO_LARGE;
            }

            $name = is_string($attachment['Name'] ?? null) ? $attachment['Name'] : '';

            $files[] = ['name' => $name, 'contents' => $contents];
        }

        return count($files) > self::MAX_ATTACHMENTS ? self::REASON_TOO_MANY_ATTACHMENTS : $files;
    }

    private function sendRejectionNotice(User $user, string $reason): void
    {
        RateLimiter::attempt(
            'inbound-email-rejected:'.$user->getKey(),
            1,
            fn () => $user->notify(new InboundRejectedNotification($reason)),
            3600,
        );
    }
}
