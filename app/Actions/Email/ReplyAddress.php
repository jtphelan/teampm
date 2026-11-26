<?php

namespace App\Actions\Email;

use App\Enums\Side;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Signed, per-recipient reply addresses: {project}_{task}_{c|s}_{user}_{version}{mac}@{reply domain}.
 *
 * The MAC is the first 20 hex characters of an HMAC-SHA256 over the project, task, side, user and the user's
 * reply_token_version, keyed with a versioned key from services.postmark.reply.keys. Bumping a user's
 * reply_token_version invalidates every address issued to them; removing a key version invalidates every
 * address signed with it.
 */
class ReplyAddress
{
    /**
     * The number of hex characters of the HMAC kept in the address.
     */
    public const int MAC_LENGTH = 20;

    /**
     * The longest local part RFC 5321 allows.
     */
    public const int MAX_LOCAL_PART_LENGTH = 64;

    /**
     * A reply address's local part, after lowercasing and removing any plus tag.
     */
    private const string LOCAL_PART_PATTERN = '/\A(?<project>[1-9]\d{0,9})_(?<task>[1-9]\d{0,9})_(?<side>[cs])_(?<user>[1-9]\d{0,9})_(?<version>[1-9]\d{0,2})(?<mac>[0-9a-f]{20})\z/';

    /**
     * The signed address a recipient replies to, to comment on the given side of the task.
     *
     * @throws RuntimeException when the reply domain or the current key is not configured
     */
    public function for(User $recipient, Task $task, Side $side): string
    {
        $version = (int) config('services.postmark.reply.current_key_version');

        $localPart = sprintf(
            '%d_%d_%s_%d_%d%s',
            $task->project_id,
            $task->getKey(),
            $side->code(),
            $recipient->getKey(),
            $version,
            $this->mac($this->key($version), $version, $task->project_id, (int) $task->getKey(), $side, (int) $recipient->getKey(), $recipient->reply_token_version),
        );

        if (strlen($localPart) > self::MAX_LOCAL_PART_LENGTH) {
            throw new RuntimeException('The reply address is longer than an email local part allows.');
        }

        return $localPart.'@'.$this->domain();
    }

    /**
     * Read a reply address. Accepts any case, a display name ("Name" <address>) and a plus tag (local+tag@domain).
     * Returns null for anything that is not exactly a reply address at the reply domain.
     */
    public function parse(string $address): ?ParsedReplyAddress
    {
        $address = trim($address);

        if (preg_match('/<([^<>]+)>\s*\z/', $address, $matches) === 1) {
            $address = trim($matches[1]);
        }

        $address = Str::lower($address);
        $domain = Str::lower((string) config('services.postmark.reply.domain'));

        if ($domain === '' || substr_count($address, '@') !== 1) {
            return null;
        }

        [$localPart, $addressDomain] = explode('@', $address);

        if ($addressDomain !== $domain) {
            return null;
        }

        $localPart = Str::before($localPart, '+');

        if (strlen($localPart) > self::MAX_LOCAL_PART_LENGTH || preg_match(self::LOCAL_PART_PATTERN, $localPart, $parts) !== 1) {
            return null;
        }

        return new ParsedReplyAddress(
            projectId: (int) $parts['project'],
            taskId: (int) $parts['task'],
            side: Side::fromCode($parts['side']),
            userId: (int) $parts['user'],
            version: (int) $parts['version'],
            mac: $parts['mac'],
        );
    }

    /**
     * Determine whether the address was signed for this user, with a key version that is still configured and the
     * user's current reply token version.
     */
    public function verify(ParsedReplyAddress $address, User $user): bool
    {
        if ((int) $user->getKey() !== $address->userId) {
            return false;
        }

        $key = $this->configuredKeys()[$address->version] ?? null;

        if ($key === null) {
            return false;
        }

        $expected = $this->mac($key, $address->version, $address->projectId, $address->taskId, $address->side, $address->userId, $user->reply_token_version);

        return hash_equals($expected, $address->mac);
    }

    private function mac(string $key, int $version, int $projectId, int $taskId, Side $side, int $userId, int $tokenVersion): string
    {
        $message = sprintf('reply|v%d|p:%d|t:%d|s:%s|u:%d|n:%d', $version, $projectId, $taskId, $side->code(), $userId, $tokenVersion);

        return substr(hash_hmac('sha256', $message, $key), 0, self::MAC_LENGTH);
    }

    /**
     * @throws RuntimeException when the key version is not configured
     */
    private function key(int $version): string
    {
        return $this->configuredKeys()[$version]
            ?? throw new RuntimeException("Reply key version [{$version}] is not configured.");
    }

    /**
     * The configured key ring, by version, with base64-encoded keys decoded. Empty keys are dropped.
     *
     * @return array<int, string>
     */
    private function configuredKeys(): array
    {
        $keys = [];

        foreach ((array) config('services.postmark.reply.keys', []) as $version => $key) {
            $key = (string) $key;

            if (Str::startsWith($key, 'base64:')) {
                $key = (string) base64_decode(Str::after($key, 'base64:'), true);
            }

            if ($key !== '') {
                $keys[(int) $version] = $key;
            }
        }

        return $keys;
    }

    /**
     * @throws RuntimeException when the reply domain is not configured
     */
    private function domain(): string
    {
        $domain = Str::lower((string) config('services.postmark.reply.domain'));

        return $domain !== '' ? $domain : throw new RuntimeException('The reply domain is not configured.');
    }
}
