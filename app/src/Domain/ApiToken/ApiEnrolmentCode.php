<?php

declare(strict_types=1);

namespace App\Domain\ApiToken;

use App\Doctrine\UtcDateTimeImmutableType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A one-time enrolment code (FLE-423): a project member minted it in the web UI for one token profile; a client
 * exchanges it once over HTTPS for a token. Only the sha256 digest of the code is stored.
 */
#[ORM\Entity]
#[ORM\Table(name: 'api_enrolment_code')]
#[ORM\UniqueConstraint(name: 'uniq_api_enrolment_code_hash', columns: ['code_hash'])]
class ApiEnrolmentCode
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $codeHash;

    #[ORM\Column(type: Types::INTEGER)]
    private int $profileId;

    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $owner;

    #[ORM\Column(type: UtcDateTimeImmutableType::NAME)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: UtcDateTimeImmutableType::NAME)]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(type: UtcDateTimeImmutableType::NAME, nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    public function __construct(string $codeHash, int $profileId, string $owner, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt)
    {
        $this->codeHash = $codeHash;
        $this->profileId = $profileId;
        $this->owner = $owner;
        $this->createdAt = $createdAt;
        $this->expiresAt = $expiresAt;
    }

    public function id(): ?int
    {
        return $this->id;
    }

    public function codeHash(): string
    {
        return $this->codeHash;
    }

    public function profileId(): int
    {
        return $this->profileId;
    }

    public function owner(): string
    {
        return $this->owner;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function expiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function usedAt(): ?\DateTimeImmutable
    {
        return $this->usedAt;
    }
}
