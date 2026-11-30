<?php

declare(strict_types=1);

namespace App\Fleet\Instances;

use App\Domain\ApiIdempotency\ApiIdempotencyKey;

/** FLE-385: the request lost the race for its `Idempotency-Key`; nothing was written and the winner's job is the answer. */
final class IdempotentReplay extends \RuntimeException
{
    public function __construct(public readonly ApiIdempotencyKey $row)
    {
        parent::__construct('This Idempotency-Key was just used by another request.');
    }
}
