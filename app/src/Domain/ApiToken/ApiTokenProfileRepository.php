<?php

declare(strict_types=1);

namespace App\Domain\ApiToken;

use Doctrine\ORM\EntityManagerInterface;

final readonly class ApiTokenProfileRepository
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function find(int $id): ?ApiTokenProfile
    {
        return $this->em->getRepository(ApiTokenProfile::class)->find($id);
    }

    public function findByProjectAndName(string $project, string $name): ?ApiTokenProfile
    {
        return $this->em->getRepository(ApiTokenProfile::class)->findOneBy(['project' => $project, 'name' => $name]);
    }

    /**
     * @return list<ApiTokenProfile> ordered by project then name
     */
    public function all(): array
    {
        return $this->em->getRepository(ApiTokenProfile::class)->findBy([], ['project' => 'ASC', 'name' => 'ASC']);
    }

    /**
     * @param list<string> $projects
     *
     * @return list<ApiTokenProfile>
     */
    public function forProjects(array $projects): array
    {
        if ([] === $projects) {
            return [];
        }

        return $this->em->getRepository(ApiTokenProfile::class)->findBy(['project' => $projects], ['project' => 'ASC', 'name' => 'ASC']);
    }

    public function save(ApiTokenProfile $profile): void
    {
        $this->em->persist($profile);
        $this->em->flush();
    }

    public function remove(ApiTokenProfile $profile): void
    {
        $this->em->remove($profile);
        $this->em->flush();
    }
}
