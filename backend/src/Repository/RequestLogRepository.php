<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Provider;
use App\Entity\RequestLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<RequestLog> */
class RequestLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RequestLog::class);
    }

    /** @return RequestLog[] */
    public function findByProvider(Provider $provider, int $limit = 50, bool $onlyErrors = false): array
    {
        $qb = $this->createQueryBuilder('l')
            ->andWhere('l.provider = :provider')
            // Явно задаём тип: без него Doctrine биндит Uuid строкой и сравнение
            // с BINARY(16) не находит ничего.
            ->setParameter('provider', $provider->getId(), 'uuid')
            ->orderBy('l.createdAt', 'DESC')
            ->addOrderBy('l.id', 'DESC')
            ->setMaxResults(max(1, $limit));

        if ($onlyErrors) {
            $qb->andWhere('l.statusCode IS NULL OR l.statusCode < 200 OR l.statusCode >= 300');
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Последние записи по всем провайдерам — для Dashboard.
     *
     * @return RequestLog[]
     */
    public function findLatest(int $limit = 50, bool $onlyErrors = false): array
    {
        $qb = $this->createQueryBuilder('l')
            ->leftJoin('l.provider', 'p')
            ->addSelect('p')
            ->orderBy('l.createdAt', 'DESC')
            ->addOrderBy('l.id', 'DESC')
            ->setMaxResults(max(1, $limit));

        if ($onlyErrors) {
            $qb->andWhere('l.statusCode IS NULL OR l.statusCode < 200 OR l.statusCode >= 300');
        }

        return $qb->getQuery()->getResult();
    }

    public function countAll(bool $onlyErrors = false): int
    {
        $qb = $this->createQueryBuilder('l')->select('COUNT(l.id)');

        if ($onlyErrors) {
            $qb->andWhere('l.statusCode IS NULL OR l.statusCode < 200 OR l.statusCode >= 300');
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    public function countByProvider(Provider $provider, bool $onlyErrors = false): int
    {
        $qb = $this->createQueryBuilder('l')
            ->select('COUNT(l.id)')
            ->andWhere('l.provider = :provider')
            ->setParameter('provider', $provider->getId(), 'uuid');

        if ($onlyErrors) {
            $qb->andWhere('l.statusCode IS NULL OR l.statusCode < 200 OR l.statusCode >= 300');
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Удаляет старые записи, чтобы лог не рос бесконечно.
     */
    public function pruneOlderThan(\DateTimeImmutable $before, ?Provider $provider = null): int
    {
        $qb = $this->createQueryBuilder('l')
            ->delete()
            ->where('l.createdAt < :before')
            ->setParameter('before', $before);

        if ($provider !== null) {
            $qb->andWhere('l.provider = :provider')
                ->setParameter('provider', $provider->getId(), 'uuid');
        }

        return (int) $qb->getQuery()->execute();
    }

    public function deleteByProvider(Provider $provider): int
    {
        return (int) $this->createQueryBuilder('l')
            ->delete()
            ->where('l.provider = :provider')
            ->setParameter('provider', $provider->getId(), 'uuid')
            ->getQuery()
            ->execute();
    }
}
