<?php

declare(strict_types=1);

namespace App\Api\Token;

/**
 * A token reached the absolute limit of its self-renewal (90 days after the first approval): a person must approve again.
 */
final class RenewalLimitReached extends \RuntimeException
{
    public function __construct(public readonly \DateTimeImmutable $limit)
    {
        parent::__construct('This token reached its renewal limit; ask an administrator or mint a new one from your profile.');
    }
}
