<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Order;
use App\Enum\OrderStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Order>
 */
class OrderRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Order::class);
    }

    public function createListQueryBuilder(?string $ownerId = null, ?OrderStatus $status = null): QueryBuilder
    {
        $qb = $this->createQueryBuilder('o')
            ->leftJoin('o.items', 'i')
            ->addSelect('i')
            ->orderBy('o.createdAt', 'DESC')
            ->addOrderBy('o.id', 'DESC');

        if ($ownerId !== null) {
            $qb->andWhere('o.ownerId = :ownerId')
                ->setParameter('ownerId', $ownerId);
        }

        if ($status !== null) {
            $qb->andWhere('o.status = :status')
                ->setParameter('status', $status);
        }

        return $qb;
    }

    public function findOneByOwnerAndIdempotencyKey(string $ownerId, string $idempotencyKey): ?Order
    {
        return $this->createQueryBuilder('o')
            ->andWhere('o.ownerId = :ownerId')
            ->andWhere('o.idempotencyKey = :idempotencyKey')
            ->setParameter('ownerId', $ownerId)
            ->setParameter('idempotencyKey', $idempotencyKey)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
