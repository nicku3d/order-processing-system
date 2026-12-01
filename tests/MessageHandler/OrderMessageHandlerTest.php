<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\Order;
use App\Entity\OrderItem;
use App\Enum\OrderStatus;
use App\Message\OrderMessage;
use App\MessageHandler\OrderMessageHandler;
use App\Tests\DatabaseTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Uid\Uuid;

class OrderMessageHandlerTest extends KernelTestCase
{
    use DatabaseTestTrait;

    private EntityManagerInterface $entityManager;
    private OrderMessageHandler $handler;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabaseSchema();

        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager = $entityManager;

        /** @var OrderMessageHandler $handler */
        $handler = static::getContainer()->get(OrderMessageHandler::class);
        $this->handler = $handler;
    }

    public function testPendingOrderTransitionsToProcessedUpdatesTimestampAndIncrementsVersion(): void
    {
        $order = $this->createSampleOrder();
        $this->entityManager->persist($order);
        $this->entityManager->flush();

        $orderId = $order->getId();
        $past = new \DateTimeImmutable('-5 minutes');
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE orders SET updated_at = ? WHERE id = ?',
            [$past->format('Y-m-d H:i:s'), $orderId],
        );
        $this->entityManager->clear();

        /** @var Order|null $before */
        $before = $this->entityManager->getRepository(Order::class)->find($orderId);
        self::assertNotNull($before);
        self::assertSame(OrderStatus::Pending, $before->getStatus());
        self::assertSame(1, $before->getVersion());
        $initialUpdatedAt = $before->getUpdatedAt();
        self::assertNotNull($initialUpdatedAt);

        ($this->handler)(new OrderMessage($orderId));

        $this->entityManager->clear();

        /** @var Order|null $reloaded */
        $reloaded = $this->entityManager->getRepository(Order::class)->find($orderId);
        self::assertNotNull($reloaded);
        self::assertSame(OrderStatus::Processed, $reloaded->getStatus());
        self::assertSame(2, $reloaded->getVersion());
        self::assertGreaterThan($initialUpdatedAt, $reloaded->getUpdatedAt());
    }

    public function testIdempotentRedeliveryWhenAlreadyProcessed(): void
    {
        $order = $this->createSampleOrder();
        $order->markAsProcessed();
        $this->entityManager->persist($order);
        $this->entityManager->flush();

        $orderId = $order->getId();
        $initialVersion = $order->getVersion();
        $this->entityManager->clear();

        ($this->handler)(new OrderMessage($orderId));

        $this->entityManager->clear();

        /** @var Order|null $reloaded */
        $reloaded = $this->entityManager->getRepository(Order::class)->find($orderId);
        self::assertNotNull($reloaded);
        self::assertSame(OrderStatus::Processed, $reloaded->getStatus());
        self::assertSame($initialVersion, $reloaded->getVersion());
    }

    public function testMissingOrderThrowsUnrecoverableException(): void
    {
        $missingOrderId = Uuid::v7()->toRfc4122();

        $this->expectException(UnrecoverableMessageHandlingException::class);

        ($this->handler)(new OrderMessage($missingOrderId));
    }

    public function testCancelledOrderThrowsUnrecoverableExceptionAndPreservesStatus(): void
    {
        $order = $this->createSampleOrder();
        $order->cancel();
        $this->entityManager->persist($order);
        $this->entityManager->flush();

        $orderId = $order->getId();
        $this->entityManager->clear();

        try {
            ($this->handler)(new OrderMessage($orderId));
            self::fail('Expected UnrecoverableMessageHandlingException was not thrown.');
        } catch (UnrecoverableMessageHandlingException $e) {
            self::assertStringContainsString($orderId, $e->getMessage());
        }

        $this->entityManager->clear();

        /** @var Order|null $reloaded */
        $reloaded = $this->entityManager->getRepository(Order::class)->find($orderId);
        self::assertNotNull($reloaded);
        self::assertSame(OrderStatus::Cancelled, $reloaded->getStatus());
    }

    private function createSampleOrder(): Order
    {
        $order = new Order();
        $order->setCustomerName('Jane Doe');
        $order->setEmail('jane.doe@example.com');
        $order->setAddress('Main Street 1, Krakow');
        $order->addItem(new OrderItem($order, 1, 2, 1500));

        return $order;
    }
}
