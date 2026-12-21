<?php

declare(strict_types=1);

namespace App\Domain\ApiToken;

use App\Doctrine\UtcDateTimeImmutableType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A token profile (FLE-422): what a member of one project may mint for themselves. An administrator defines the scopes,
 * the project, the instance patterns and the lifetime; the member only picks the profile. `terminal:write` and
 * `lifecycle:destroy` are never part of a profile (see ApiTokenProfileService).
 */
#[ORM\Entity]
#[ORM\Table(name: 'api_token_profile')]
#[ORM\UniqueConstraint(name: 'uniq_api_token_profile_project_name', columns: ['project', 'name'])]
class ApiTokenProfile
{
    public const int NAME_MAX = 32;
    public const int DESCRIPTION_MAX = 255;
    public const int DEFAULT_DAYS = 30;
    public const int MAX_DAYS = 90;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(type: Types::STRING, length: self::NAME_MAX)]
    private string $name;

    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $project;

    #[ORM\Column(type: Types::STRING, length: self::DESCRIPTION_MAX)]
    private string $description;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $scopes;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $instanceGlobs;

    #[ORM\Column(type: Types::INTEGER)]
    private int $lifetimeDays;

    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $createdBy;

    #[ORM\Column(type: UtcDateTimeImmutableType::NAME)]
    private \DateTimeImmutable $createdAt;

    /**
     * @param list<string> $scopes
     * @param list<string> $instanceGlobs
     */
    public function __construct(string $name, string $project, string $description, array $scopes, array $instanceGlobs, int $lifetimeDays, string $createdBy, \DateTimeImmutable $createdAt)
    {
        $this->name = $name;
        $this->project = $project;
        $this->description = $description;
        $this->scopes = $scopes;
        $this->instanceGlobs = $instanceGlobs;
        $this->lifetimeDays = $lifetimeDays;
        $this->createdBy = $createdBy;
        $this->createdAt = $createdAt;
    }

    public function id(): ?int
    {
        return $this->id;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function project(): string
    {
        return $this->project;
    }

    public function description(): string
    {
        return $this->description;
    }

    /** @return list<string> */
    public function scopes(): array
    {
        return $this->scopes;
    }

    /** @return list<string> */
    public function instanceGlobs(): array
    {
        return $this->instanceGlobs;
    }

    public function lifetimeDays(): int
    {
        return $this->lifetimeDays;
    }

    public function createdBy(): string
    {
        return $this->createdBy;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
