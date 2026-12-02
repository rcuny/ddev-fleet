<?php

declare(strict_types=1);

namespace App\Domain\ApiIdempotency;

use App\Doctrine\UtcDateTimeImmutableType;
use App\Domain\Job\Job;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * FLE-385: an `Idempotency-Key` the API accepted, with the job it created. The row is persisted in the same flush as the
 * job, so the unique index (token, key) settles two requests that carry the same key together. No response body is
 * stored: a replay is rebuilt from the job. A row older than 24 hours is never honoured and is purged by `JobPruner`.
 */
#[ORM\Entity]
#[ORM\Table(name: 'api_idempotency_key')]
#[ORM\UniqueConstraint(name: 'uniq_api_idempotency_token_key', columns: ['token_id', 'idem_key'])]
#[ORM\Index(name: 'idx_api_idempotency_created', columns: ['created_at'])]
class ApiIdempotencyKey
{
    public const int TTL_HOURS = 24;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(type: Types::INTEGER)]
        private int $tokenId,
        #[ORM\Column(name: 'idem_key', type: Types::STRING, length: 128)]
        private string $key,
        #[ORM\Column(type: Types::STRING, length: 32)]
        private string $operation,
        #[ORM\Column(type: Types::STRING, length: 64, options: ['fixed' => true])]
        private string $fingerprint,
        #[ORM\ManyToOne(targetEntity: Job::class)]
        #[ORM\JoinColumn(name: 'job_id', nullable: false, onDelete: 'CASCADE')]
        private Job $job,
        #[ORM\Column(type: UtcDateTimeImmutableType::NAME)]
        private \DateTimeImmutable $createdAt,
    ) {
    }

    public function id(): ?int
    {
        return $this->id;
    }

    public function tokenId(): int
    {
        return $this->tokenId;
    }

    public function key(): string
    {
        return $this->key;
    }

    public function operation(): string
    {
        return $this->operation;
    }

    public function fingerprint(): string
    {
        return $this->fingerprint;
    }

    public function job(): Job
    {
        return $this->job;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
