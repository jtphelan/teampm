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
 * exist and be active, the signature must verify, the From address must be the user's, the task must exist in the
 * address's project and be visible to them, and they must be allowed to comment on the side. Only the text body is
 * used, escaped. Unknown senders and bad signatures are dropped silently; a known user who is turned away gets a
 * notice at their registered address, at most once an hour.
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

    public const string REASON_SENDER_MISMATCH = 'sender_mismatch';

    public const string REASON_TASK_UNAVAILABLE = 'task_unavailable';

    public const string REASON_SIDE_NOT_ALLOWED = 'side_not_allowed';

    public const string REASON_ATTACHMENT_TOO_LARGE = 'attachment_too_large';

    public const string REASON_TOO_MANY_ATTACHMENTS = 'too_many_attachments';

    public const string REASON_EMPTY = 'empty';

    /**
     * The most files one reply may attach.
     */
    public const int MAX_ATTACHMENTS = 10;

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

        if (Str::lower($this->sender($payload)) !== Str::lower(trim($user->email))) {
            return $this->finish($email, InboundEmailStatus::Rejected, self::REASON_SENDER_MISMATCH, $user);
        }

        $task = Task::query()->withTrashed()->find($address->taskId);

        if ($task === null || $task->trashed() || (int) $task->project_id !== $address->projectId || Gate::forUser($user)->denies('view', $task)) {
            return $this->finish($email, InboundEmailStatus::Rejected, self::REASON_TASK_UNAVAILABLE, $user);
        }

        $email->task()->associate($task);

        if (Gate::forUser($user)->denies('create', [Comment::class, $task, $address->side])) {
            return $this->finish($email, InboundEmailStatus::Rejected, self::REASON_SIDE_NOT_ALLOWED, $user);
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
