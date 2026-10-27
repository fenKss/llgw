<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ModelConfig;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ModelConfig> */
class ModelConfigRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ModelConfig::class);
    }

    /** @return ModelConfig[] */
    public function findForActiveProviders(): array
    {
        return $this->createQueryBuilder('m')
            ->addSelect('p')
            ->join('m.provider', 'p')
            ->where('p.isActive = :active')
            ->setParameter('active', true)
            ->orderBy('p.priority', 'ASC')
            ->addOrderBy('m.priority', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
