<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\OutboxEvent;
use App\Message\OrderMessage;
use App\Repository\OutboxEventRepository;
use App\Service\OutboxRelayService;
use App\Tests\DatabaseTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

class OutboxRelayServiceTest extends KernelTestCase
{
    use DatabaseTestTrait;

    private EntityManagerInterface $entityManager;
    private OutboxEventRepository $outboxEventRepository;
    private InMemoryTransport $amqpTransport;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabaseSchema();

        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager = $entityManager;

        /** @var OutboxEventRepository $outboxEventRepository */
        $outboxEventRepository = static::getContainer()->get(OutboxEventRepository::class);
        $this->outboxEventRepository = $outboxEventRepository;

        /** @var InMemoryTransport $amqpTransport */
        $amqpTransport = static::getContainer()->get('messenger.transport.amqp');
        $this->amqpTransport = $amqpTransport;
        $this->amqpTransport->reset();
    }

    public function testPublishEventSuccessMarksPublishedAndDispatchesMessage(): void
    {
        $orderId = Uuid::v7()->toRfc4122();
        $event = new OutboxEvent($orderId, 'order.created', ['orderId' => $orderId]);
        $this->entityManager->persist($event);
        $this->entityManager->flush();

        /** @var OutboxRelayService $service */
        $service = static::getContainer()->get(OutboxRelayService::class);
        $result = $service->publishEvent($event);

        self::assertTrue($result);
        self::assertNotNull($event->getPublishedAt());
        self::assertNull($event->getLastError());

        $this->entityManager->clear();

        /** @var OutboxEvent|null $reloaded */
        $reloaded = $this->outboxEventRepository->find($event->getId());
        self::assertNotNull($reloaded);
        self::assertNotNull($reloaded->getPublishedAt());
        self::assertNull($reloaded->getLastError());

        $sent = $this->amqpTransport->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(OrderMessage::class, $message);
        self::assertSame($orderId, $message->getOrderId());
    }

    public function testPublishEventFailureRecordsAttemptAndError(): void
    {
        $orderId = Uuid::v7()->toRfc4122();
        $event = new OutboxEvent($orderId, 'order.created', ['orderId' => $orderId]);
        $this->entityManager->persist($event);
        $this->entityManager->flush();

        $failingService = new OutboxRelayService(
            $this->outboxEventRepository,
            $this->entityManager,
            $this->createFailingMessageBus('RabbitMQ connection refused'),
            new NullLogger(),
        );

        $result = $failingService->publishEvent($event);

        self::assertFalse($result);
        self::assertNull($event->getPublishedAt());
        self::assertSame(1, $event->getAttempts());
        self::assertSame('RabbitMQ connection refused', $event->getLastError());

        $this->entityManager->clear();

        /** @var OutboxEvent|null $reloaded */
        $reloaded = $this->outboxEventRepository->find($event->getId());
        self::assertNotNull($reloaded);
        self::assertNull($reloaded->getPublishedAt());
        self::assertSame(1, $reloaded->getAttempts());
        self::assertSame('RabbitMQ connection refused', $reloaded->getLastError());
        self::assertCount(0, $this->amqpTransport->getSent());
    }

    public function testRelayPendingRecoversPreviouslyFailedEventsOnceBusSucceeds(): void
    {
        $orderId1 = Uuid::v7()->toRfc4122();
        $orderId2 = Uuid::v7()->toRfc4122();
        $event1 = new OutboxEvent($orderId1, 'order.created', ['orderId' => $orderId1]);
        $event2 = new OutboxEvent($orderId2, 'order.created', ['orderId' => $orderId2]);

        $this->entityManager->persist($event1);
        $this->entityManager->persist($event2);
        $this->entityManager->flush();

        $failingService = new OutboxRelayService(
            $this->outboxEventRepository,
            $this->entityManager,
            $this->createFailingMessageBus('Broker temporarily unavailable'),
            new NullLogger(),
        );

        self::assertSame(0, $failingService->relayPending());
        self::assertSame(1, $event1->getAttempts());
        self::assertSame(1, $event2->getAttempts());
        self::assertNull($event1->getPublishedAt());
        self::assertNull($event2->getPublishedAt());
        self::assertCount(0, $this->amqpTransport->getSent());

        /** @var OutboxRelayService $recoveringService */
        $recoveringService = static::getContainer()->get(OutboxRelayService::class);
        $relayed = $recoveringService->relayPending();

        self::assertSame(2, $relayed);
        self::assertSame(0, $recoveringService->relayPending());

        $this->entityManager->clear();

        /** @var OutboxEvent|null $reloaded1 */
        $reloaded1 = $this->outboxEventRepository->find($event1->getId());
        /** @var OutboxEvent|null $reloaded2 */
        $reloaded2 = $this->outboxEventRepository->find($event2->getId());

        self::assertNotNull($reloaded1);
        self::assertNotNull($reloaded2);
        self::assertNotNull($reloaded1->getPublishedAt());
        self::assertNotNull($reloaded2->getPublishedAt());
        self::assertNull($reloaded1->getLastError());
        self::assertNull($reloaded2->getLastError());
        self::assertSame(1, $reloaded1->getAttempts());
        self::assertSame(1, $reloaded2->getAttempts());

        $sent = $this->amqpTransport->getSent();
        self::assertCount(2, $sent);
        $dispatchedOrderIds = array_map(
            static fn (Envelope $envelope): string => $envelope->getMessage()->getOrderId(),
            $sent,
        );
        self::assertContains($orderId1, $dispatchedOrderIds);
        self::assertContains($orderId2, $dispatchedOrderIds);
    }

    private function createFailingMessageBus(string $errorMessage): MessageBusInterface
    {
        return new class($errorMessage) implements MessageBusInterface {
            public function __construct(
                private readonly string $errorMessage,
            ) {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                throw new TransportException($this->errorMessage);
            }
        };
    }
}
