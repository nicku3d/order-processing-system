<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Dto\CreateOrderRequest;
use App\Dto\OrderProductInput;
use App\Entity\Order;
use App\Entity\OutboxEvent;
use App\Enum\OrderStatus;
use App\Message\OrderMessage;
use App\Repository\OrderRepository;
use App\Repository\OutboxEventRepository;
use App\Service\OrderService;
use App\Service\OutboxRelayService;
use App\Tests\DatabaseTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

class OrderServiceTest extends KernelTestCase
{
    use DatabaseTestTrait;

    private EntityManagerInterface $entityManager;
    private OrderRepository $orderRepository;
    private OutboxEventRepository $outboxEventRepository;
    private OrderService $orderService;
    private InMemoryTransport $amqpTransport;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabaseSchema();

        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager = $entityManager;

        /** @var OrderRepository $orderRepository */
        $orderRepository = static::getContainer()->get(OrderRepository::class);
        $this->orderRepository = $orderRepository;

        /** @var OutboxEventRepository $outboxEventRepository */
        $outboxEventRepository = static::getContainer()->get(OutboxEventRepository::class);
        $this->outboxEventRepository = $outboxEventRepository;

        /** @var OrderService $orderService */
        $orderService = static::getContainer()->get(OrderService::class);
        $this->orderService = $orderService;

        /** @var InMemoryTransport $amqpTransport */
        $amqpTransport = static::getContainer()->get('messenger.transport.amqp');
        $this->amqpTransport = $amqpTransport;
        $this->amqpTransport->reset();
    }

    public function testCreateOrderAtomicallyPersistsOrderItemsAndPublishedOutboxEvent(): void
    {
        $dto = $this->createOrderDto();
        $result = $this->orderService->createOrder($dto, 'owner-1', 'idem-key-1');

        self::assertTrue($result->created);
        $orderId = $result->order->getId();

        $this->entityManager->clear();

        /** @var Order|null $persistedOrder */
        $persistedOrder = $this->orderRepository->find($orderId);
        self::assertNotNull($persistedOrder);
        self::assertSame('owner-1', $persistedOrder->getOwnerId());
        self::assertSame('idem-key-1', $persistedOrder->getIdempotencyKey());
        self::assertSame('EUR', $persistedOrder->getCurrency());
        self::assertSame(4500, $persistedOrder->getTotalAmount());
        self::assertCount(2, $persistedOrder->getItems());

        /** @var list<OutboxEvent> $outboxEvents */
        $outboxEvents = $this->outboxEventRepository->findBy(['orderId' => $orderId]);
        self::assertCount(1, $outboxEvents);
        self::assertSame('order.created', $outboxEvents[0]->getEventType());
        self::assertNotNull($outboxEvents[0]->getPublishedAt());
        self::assertNull($outboxEvents[0]->getLastError());

        $sent = $this->amqpTransport->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(OrderMessage::class, $message);
        self::assertSame($orderId, $message->getOrderId());
    }

    public function testCreateOrderIdempotentReplayReturnsExistingOrderWithoutDuplicates(): void
    {
        $dto = $this->createOrderDto();

        $first = $this->orderService->createOrder($dto, 'owner-1', 'shared-key');
        self::assertTrue($first->created);

        $second = $this->orderService->createOrder($dto, 'owner-1', 'shared-key');
        self::assertFalse($second->created);
        self::assertSame($first->order->getId(), $second->order->getId());

        $this->entityManager->clear();

        self::assertCount(1, $this->orderRepository->findAll());
        self::assertCount(1, $this->outboxEventRepository->findAll());
        self::assertCount(1, $this->amqpTransport->getSent());
    }

    public function testCreateOrderSurvivesBrokerOutageAndRecoversViaRelayPending(): void
    {
        $failingBus = $this->createMock(MessageBusInterface::class);
        $failingBus->expects(self::once())
            ->method('dispatch')
            ->willThrowException(new TransportException('Broker connection timed out'));

        $failingRelayService = new OutboxRelayService(
            $this->outboxEventRepository,
            $this->entityManager,
            $failingBus,
            new NullLogger(),
        );
        $orderServiceWithFailingBroker = new OrderService(
            $this->entityManager,
            $this->orderRepository,
            $failingRelayService,
        );

        $result = $orderServiceWithFailingBroker->createOrder($this->createOrderDto(), 'owner-2', 'outage-key');
        self::assertTrue($result->created);
        $orderId = $result->order->getId();

        $this->entityManager->clear();

        /** @var Order|null $persistedOrder */
        $persistedOrder = $this->orderRepository->find($orderId);
        self::assertNotNull($persistedOrder);
        self::assertCount(2, $persistedOrder->getItems());

        /** @var list<OutboxEvent> $outboxEvents */
        $outboxEvents = $this->outboxEventRepository->findBy(['orderId' => $orderId]);
        self::assertCount(1, $outboxEvents);
        self::assertNull($outboxEvents[0]->getPublishedAt());
        self::assertSame(1, $outboxEvents[0]->getAttempts());
        self::assertSame('Broker connection timed out', $outboxEvents[0]->getLastError());
        self::assertCount(0, $this->amqpTransport->getSent());

        /** @var OutboxRelayService $workingRelayService */
        $workingRelayService = static::getContainer()->get(OutboxRelayService::class);
        $relayedCount = $workingRelayService->relayPending();
        self::assertSame(1, $relayedCount);

        $this->entityManager->clear();

        /** @var OutboxEvent|null $recoveredEvent */
        $recoveredEvent = $this->outboxEventRepository->find($outboxEvents[0]->getId());
        self::assertNotNull($recoveredEvent);
        self::assertNotNull($recoveredEvent->getPublishedAt());
        self::assertNull($recoveredEvent->getLastError());

        $sent = $this->amqpTransport->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(OrderMessage::class, $message);
        self::assertSame($orderId, $message->getOrderId());
    }

    public function testCancelOrderTransitionsToCancelledAndRejectsSecondCancellation(): void
    {
        $result = $this->orderService->createOrder($this->createOrderDto());
        $cancelled = $this->orderService->cancelOrder($result->order);

        self::assertSame(OrderStatus::Cancelled, $cancelled->getStatus());

        $this->entityManager->clear();

        /** @var Order|null $reloaded */
        $reloaded = $this->orderRepository->find($cancelled->getId());
        self::assertNotNull($reloaded);
        self::assertSame(OrderStatus::Cancelled, $reloaded->getStatus());

        $this->expectException(\DomainException::class);
        $this->orderService->cancelOrder($reloaded);
    }

    private function createOrderDto(): CreateOrderRequest
    {
        $product1 = new OrderProductInput();
        $product1->id = 10;
        $product1->quantity = 2;
        $product1->unitPrice = 1500;

        $product2 = new OrderProductInput();
        $product2->id = 20;
        $product2->quantity = 1;
        $product2->unitPrice = 1500;

        $dto = new CreateOrderRequest();
        $dto->customerName = 'Alice Smith';
        $dto->email = 'alice@example.com';
        $dto->address = 'Market Square 5, Gdansk';
        $dto->currency = 'EUR';
        $dto->products = [$product1, $product2];

        return $dto;
    }
}
