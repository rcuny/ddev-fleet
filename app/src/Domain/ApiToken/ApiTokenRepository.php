<?php

declare(strict_types=1);

namespace App\Domain\ApiToken;

use App\Doctrine\UtcDateTimeImmutableType;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ApiTokenRepository
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function find(int $id): ?ApiToken
    {
        return $this->em->getRepository(ApiToken::class)->find($id);
    }

    public function findByHash(string $hash): ?ApiToken
    {
        return $this->em->getRepository(ApiToken::class)->findOneBy(['tokenHash' => $hash]);
    }

    /**
     * @return list<ApiToken> newest first
     */
    public function all(): array
    {
        return $this->em->getRepository(ApiToken::class)->findBy([], ['id' => 'DESC']);
    }

    /**
     * @return list<ApiToken> the tokens a member minted from profiles, newest first
     */
    public function ownedBy(string $owner): array
    {
        return $this->em->getRepository(ApiToken::class)->findBy(['owner' => $owner], ['id' => 'DESC']);
    }

    /**
     * @return list<ApiToken> the tokens minted from a profile, newest first
     */
    public function ofProfile(int $profileId): array
    {
        return $this->em->getRepository(ApiToken::class)->findBy(['profileId' => $profileId], ['id' => 'DESC']);
    }

    /** Whether a rotation already produced a successor of this token (so it is in, or past, its grace period). */
    public function hasSuccessor(int $id): bool
    {
        return null !== $this->em->getRepository(ApiToken::class)->findOneBy(['rotatedFrom' => $id]);
    }

    /**
     * Revokes the token only if it is still active, in one conditional UPDATE, so two concurrent renewals cannot both win.
     * Returns false (and changes nothing) when another request revoked it first.
     */
    public function revokeIfActive(ApiToken $token, \DateTimeImmutable $now): bool
    {
        $changed = (int) $this->em->createQueryBuilder()
            ->update(ApiToken::class, 't')
            ->set('t.revokedAt', ':now')
            ->where('t.id = :id')
            ->andWhere('t.revokedAt IS NULL')
            ->setParameter('now', $now, UtcDateTimeImmutableType::NAME)
            ->setParameter('id', $token->id())
            ->getQuery()
            ->execute();
        if (1 !== $changed) {
            return false;
        }
        $this->em->refresh($token);

        return true;
    }

    /**
     * Runs $work in one transaction (BEGIN IMMEDIATE on SQLite, see SqliteImmediateTransactionMiddleware): it joins an
     * open one. A read-then-write such as the per-profile cap cannot interleave with another writer.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function transactional(callable $work): mixed
    {
        return $this->em->wrapInTransaction($work);
    }

    public function save(ApiToken $token): void
    {
        $this->em->persist($token);
        $this->em->flush();
    }
}
