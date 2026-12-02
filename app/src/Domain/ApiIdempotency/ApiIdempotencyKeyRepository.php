<?php

declare(strict_types=1);

namespace App\Domain\ApiIdempotency;

use App\Doctrine\UtcDateTimeImmutableType;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ApiIdempotencyKeyRepository
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** The row for this token and key that is younger than 24 hours at $now; an older one is ignored. */
    public function findFresh(int $tokenId, string $key, \DateTimeImmutable $now): ?ApiIdempotencyKey
    {
        $row = $this->em->getRepository(ApiIdempotencyKey::class)->findOneBy(['tokenId' => $tokenId, 'key' => $key]);
        if (!$row instanceof ApiIdempotencyKey || $row->createdAt() < $now->modify(\sprintf('-%d hours', ApiIdempotencyKey::TTL_HOURS))) {
            return null;
        }

        return $row;
    }

    /**
     * Deletes this token's row for $key when it is older than 24 hours at $now (Doctrine runs inserts before deletes in
     * one flush, so the expired row must go before the new one is inserted under the same unique index).
     */
    public function dropExpired(int $tokenId, string $key, \DateTimeImmutable $now): void
    {
        $this->em->getConnection()->executeStatement(
            'DELETE FROM api_idempotency_key WHERE token_id = :token AND idem_key = :key AND created_at < :before',
            ['token' => $tokenId, 'key' => $key, 'before' => $now->modify(\sprintf('-%d hours', ApiIdempotencyKey::TTL_HOURS))],
            ['before' => UtcDateTimeImmutableType::NAME],
        );
    }

    /** Deletes the rows created before $before; returns how many. */
    public function pruneBefore(\DateTimeImmutable $before): int
    {
        return (int) $this->em->getConnection()->executeStatement(
            'DELETE FROM api_idempotency_key WHERE created_at < :before',
            ['before' => $before],
            ['before' => UtcDateTimeImmutableType::NAME],
        );
    }
}
