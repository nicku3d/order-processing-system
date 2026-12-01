<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\OutboxEvent;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OutboxEvent>
 */
class OutboxEventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OutboxEvent::class);
    }

    /**
     * @return list<OutboxEvent>
     */
    public function findUnpublished(int $limit = 100): array
    {
        /** @var list<OutboxEvent> */
        return $this->createQueryBuilder('e')
            ->andWhere('e.publishedAt IS NULL')
            ->orderBy('e.createdAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
