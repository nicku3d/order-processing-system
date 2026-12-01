<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Order;
use App\Entity\OrderItem;
use App\Enum\OrderStatus;
use App\Tests\DatabaseTestTrait;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class OrderTest extends KernelTestCase
{
    use DatabaseTestTrait;

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabaseSchema();

        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager = $entityManager;
    }

    public function testOrderStatusValidAndInvalidTransitions(): void
    {
        self::assertFalse(OrderStatus::Pending->isTerminal());
        self::assertFalse(OrderStatus::Processing->isTerminal());
        self::assertTrue(OrderStatus::Processed->isTerminal());
        self::assertTrue(OrderStatus::Failed->isTerminal());
        self::assertTrue(OrderStatus::Cancelled->isTerminal());

        self::assertTrue(OrderStatus::Pending->canTransitionTo(OrderStatus::Processing));
        self::assertTrue(OrderStatus::Pending->canTransitionTo(OrderStatus::Processed));
        self::assertTrue(OrderStatus::Pending->canTransitionTo(OrderStatus::Failed));
        self::assertTrue(OrderStatus::Pending->canTransitionTo(OrderStatus::Cancelled));
        self::assertFalse(OrderStatus::Pending->canTransitionTo(OrderStatus::Pending));

        self::assertTrue(OrderStatus::Processing->canTransitionTo(OrderStatus::Processed));
        self::assertTrue(OrderStatus::Processing->canTransitionTo(OrderStatus::Failed));
        self::assertTrue(OrderStatus::Processing->canTransitionTo(OrderStatus::Cancelled));
        self::assertFalse(OrderStatus::Processing->canTransitionTo(OrderStatus::Pending));
        self::assertFalse(OrderStatus::Processing->canTransitionTo(OrderStatus::Processing));

        foreach ([OrderStatus::Processed, OrderStatus::Failed, OrderStatus::Cancelled] as $terminal) {
            foreach (OrderStatus::cases() as $next) {
                self::assertFalse($terminal->canTransitionTo($next));
            }
        }

        $order = $this->createSampleOrder();
        self::assertSame(OrderStatus::Pending, $order->getStatus());

        $order->markAsProcessing();
        self::assertSame(OrderStatus::Processing, $order->getStatus());

        $order->markAsProcessed();
        self::assertSame(OrderStatus::Processed, $order->getStatus());

        $cancelledOrder = $this->createSampleOrder();
        $cancelledOrder->cancel();
        self::assertSame(OrderStatus::Cancelled, $cancelledOrder->getStatus());

        $failedOrder = $this->createSampleOrder();
        $failedOrder->markAsFailed();
        self::assertSame(OrderStatus::Failed, $failedOrder->getStatus());

        $this->expectException(\DomainException::class);
        $order->cancel();
    }

    public function testOrderItemInvariantsAndTotalCalculation(): void
    {
        $order = $this->createSampleOrder();

        $item1 = new OrderItem($order, 10, 2, 1550);
        $item2 = new OrderItem($order, 20, 3, 500);
        $itemFree = new OrderItem($order, 30, 1, 0);

        self::assertSame(3100, $item1->getLineTotal());
        self::assertSame(1500, $item2->getLineTotal());
        self::assertSame(0, $itemFree->getLineTotal());

        $order->addItem($item1);
        self::assertSame(3100, $order->getTotalAmount());

        $order->addItem($item2);
        $order->addItem($itemFree);
        self::assertSame(4600, $order->getTotalAmount());

        $order->removeItem($item1);
        self::assertSame(1500, $order->getTotalAmount());
    }

    public function testOrderItemRejectsInvalidProductId(): void
    {
        $order = $this->createSampleOrder();

        $this->expectException(\InvalidArgumentException::class);
        new OrderItem($order, 0, 1, 100);
    }

    public function testOrderItemRejectsInvalidQuantity(): void
    {
        $order = $this->createSampleOrder();

        $this->expectException(\InvalidArgumentException::class);
        new OrderItem($order, 1, 0, 100);
    }

    public function testOrderItemRejectsNegativeUnitPrice(): void
    {
        $order = $this->createSampleOrder();

        $this->expectException(\InvalidArgumentException::class);
        new OrderItem($order, 1, 1, -1);
    }

    public function testLifecycleCallbacksUpdateTimestamps(): void
    {
        $order = $this->createSampleOrder();
        $order->addItem(new OrderItem($order, 1, 2, 500));

        $this->entityManager->persist($order);
        $this->entityManager->flush();

        $createdAt = $order->getCreatedAt();
        $initialUpdatedAt = $order->getUpdatedAt();
        self::assertNotNull($createdAt);
        self::assertNotNull($initialUpdatedAt);

        usleep(2000);

        $order->setAddress('New Street 99, Warsaw');
        $order->markAsProcessing();
        $this->entityManager->flush();

        self::assertGreaterThan($createdAt, $order->getUpdatedAt());
        self::assertGreaterThan($initialUpdatedAt, $order->getUpdatedAt());

        $orderId = $order->getId();
        $this->entityManager->clear();

        /** @var Order|null $reloaded */
        $reloaded = $this->entityManager->getRepository(Order::class)->find($orderId);
        self::assertNotNull($reloaded);
        self::assertSame($createdAt->format('Y-m-d H:i:s'), $reloaded->getCreatedAt()?->format('Y-m-d H:i:s'));
        self::assertSame('New Street 99, Warsaw', $reloaded->getAddress());
        self::assertSame(OrderStatus::Processing, $reloaded->getStatus());
    }

    public function testOptimisticLockingThrowsOnStaleVersion(): void
    {
        $order = $this->createSampleOrder();
        $this->entityManager->persist($order);
        $this->entityManager->flush();

        self::assertSame(1, $order->getVersion());

        $order->setAddress('Updated Address 1');
        $this->entityManager->flush();

        self::assertSame(2, $order->getVersion());

        $this->expectException(OptimisticLockException::class);
        $this->entityManager->lock($order, LockMode::OPTIMISTIC, 1);
    }

    public function testOptimisticLockingThrowsOnConcurrentFlush(): void
    {
        $order = $this->createSampleOrder();
        $this->entityManager->persist($order);
        $this->entityManager->flush();

        self::assertSame(1, $order->getVersion());

        // Simulate concurrent update bumping the version in the database
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE orders SET version = version + 1 WHERE id = ?',
            [$order->getId()],
        );

        $order->setAddress('Stale writer update');

        $this->expectException(OptimisticLockException::class);
        $this->entityManager->flush();
    }

    private function createSampleOrder(): Order
    {
        $order = new Order();
        $order->setCustomerName('Jane Doe');
        $order->setEmail('jane.doe@example.com');
        $order->setAddress('Main Street 1, Krakow');

        return $order;
    }
}
