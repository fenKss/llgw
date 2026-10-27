<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Provider;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Provider> */
class ProviderRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Provider::class);
    }

    /** @return Provider[] Все провайдеры с ключами и моделями, по возрастанию приоритета */
    public function findAllWithDetails(): array
    {
        return $this->createQueryBuilder('p')
            ->addSelect('k', 'm')
            ->leftJoin('p.apiKeys', 'k')
            ->leftJoin('p.modelConfigs', 'm')
            ->orderBy('p.priority', 'ASC')
            ->addOrderBy('p.name', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** @return Provider[] Активные провайдеры с ключами и моделями */
    public function findActiveWithDetails(): array
    {
        return $this->createQueryBuilder('p')
            ->addSelect('k', 'm')
            ->leftJoin('p.apiKeys', 'k')
            ->leftJoin('p.modelConfigs', 'm')
            ->where('p.isActive = :active')
            ->setParameter('active', true)
            ->orderBy('p.priority', 'ASC')
            ->addOrderBy('p.name', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
