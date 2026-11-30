<?php

declare(strict_types=1);

namespace App\Api\Write;

/** The `Idempotency-Key` of one write request (FLE-385): who sent it, what for and the fingerprint of the request. */
final readonly class IdempotencyClaim
{
    public function __construct(
        public int $tokenId,
        public string $key,
        public string $operation,
        public string $fingerprint,
    ) {
    }
}
