<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ApiKey;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ApiKey> */
class ApiKeyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ApiKey::class);
    }

    /** @return ApiKey[] */
    public function findAllWithProvider(): array
    {
        return $this->createQueryBuilder('k')
            ->addSelect('p')
            ->join('k.provider', 'p')
            ->orderBy('p.priority', 'ASC')
            ->addOrderBy('k.lastUsedAt', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
