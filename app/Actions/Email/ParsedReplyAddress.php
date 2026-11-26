<?php

namespace App\Actions\Email;

use App\Enums\Side;

/**
 * The parts of a well-formed reply address. Parsing does not check the signature: call ReplyAddress::verify().
 */
final readonly class ParsedReplyAddress
{
    public function __construct(
        public int $projectId,
        public int $taskId,
        public Side $side,
        public int $userId,
        public int $version,
        public string $mac,
    ) {}
}
