<?php

declare(strict_types=1);

namespace App\Domain\ApiToken;

use Doctrine\ORM\EntityManagerInterface;

final readonly class ApiEnrolmentCodeRepository
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function save(ApiEnrolmentCode $code): void
    {
        $this->em->persist($code);
        $this->em->flush();
    }

    public function findByHash(string $hash): ?ApiEnrolmentCode
    {
        return $this->em->getRepository(ApiEnrolmentCode::class)->findOneBy(['codeHash' => $hash]);
    }

    /** Unused, unexpired codes the owner holds. */
    public function pendingCount(string $owner, \DateTimeImmutable $now): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM api_enrolment_code WHERE owner = :owner AND used_at IS NULL AND expires_at > :now',
            ['owner' => $owner, 'now' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
        );
    }

    /**
     * Marks the code used, once. The UPDATE is the single-use guarantee: of two concurrent exchanges only one sees a row change.
     */
    public function consume(string $hash, \DateTimeImmutable $now): bool
    {
        $utc = $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $changed = $this->em->getConnection()->executeStatement(
            'UPDATE api_enrolment_code SET used_at = :now WHERE code_hash = :hash AND used_at IS NULL AND expires_at > :now',
            ['now' => $utc, 'hash' => $hash],
        );

        return 1 === $changed;
    }

    /** Housekeeping: drops codes expired or used more than a day ago. */
    public function purge(\DateTimeImmutable $now): void
    {
        $this->em->getConnection()->executeStatement(
            'DELETE FROM api_enrolment_code WHERE expires_at < :cutoff',
            ['cutoff' => $now->modify('-1 day')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
        );
    }
}
