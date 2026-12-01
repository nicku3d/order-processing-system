<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\OutboxEvent;
use App\Message\OrderMessage;
use App\Repository\OutboxEventRepository;
use App\Tests\DatabaseTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

final class OutboxRelayCommandTest extends KernelTestCase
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

    public function testDefaultLimitRelaysUnpublishedEventsAndDispatchesMessages(): void
    {
        $orderId1 = Uuid::v7()->toRfc4122();
        $orderId2 = Uuid::v7()->toRfc4122();

        $event1 = new OutboxEvent($orderId1, 'order.created', ['orderId' => $orderId1]);
        $event2 = new OutboxEvent($orderId2, 'order.created', ['orderId' => $orderId2]);

        $this->entityManager->persist($event1);
        $this->entityManager->persist($event2);
        $this->entityManager->flush();

        $commandTester = $this->createCommandTester();
        $exitCode = $commandTester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Relayed 2 outbox event(s).', $commandTester->getDisplay());

        $sent = $this->amqpTransport->getSent();
        self::assertCount(2, $sent);

        $dispatchedOrderIds = array_map(
            static function (Envelope $envelope): string {
                $message = $envelope->getMessage();
                self::assertInstanceOf(OrderMessage::class, $message);

                return $message->getOrderId();
            },
            $sent,
        );
        self::assertContains($orderId1, $dispatchedOrderIds);
        self::assertContains($orderId2, $dispatchedOrderIds);

        $this->entityManager->clear();

        $reloaded1 = $this->outboxEventRepository->find($event1->getId());
        $reloaded2 = $this->outboxEventRepository->find($event2->getId());
        self::assertNotNull($reloaded1);
        self::assertNotNull($reloaded2);
        self::assertNotNull($reloaded1->getPublishedAt());
        self::assertNotNull($reloaded2->getPublishedAt());
    }

    public function testPartialBatchLimitRelaysOnlyRequestedCount(): void
    {
        $orderId1 = Uuid::v7()->toRfc4122();
        $orderId2 = Uuid::v7()->toRfc4122();

        $event1 = new OutboxEvent($orderId1, 'order.created', ['orderId' => $orderId1]);
        $event2 = new OutboxEvent($orderId2, 'order.created', ['orderId' => $orderId2]);

        $this->entityManager->persist($event1);
        $this->entityManager->persist($event2);
        $this->entityManager->flush();

        $commandTester = $this->createCommandTester();
        $exitCode = $commandTester->execute(['--limit' => '1']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Relayed 1 outbox event(s).', $commandTester->getDisplay());
        self::assertCount(1, $this->amqpTransport->getSent());

        $this->entityManager->clear();

        $reloaded1 = $this->outboxEventRepository->find($event1->getId());
        $reloaded2 = $this->outboxEventRepository->find($event2->getId());
        self::assertNotNull($reloaded1);
        self::assertNotNull($reloaded2);

        $events = [$reloaded1, $reloaded2];
        $published = array_filter($events, static fn (OutboxEvent $event): bool => $event->getPublishedAt() !== null);
        $unpublished = array_filter($events, static fn (OutboxEvent $event): bool => $event->getPublishedAt() === null);

        self::assertCount(1, $published);
        self::assertCount(1, $unpublished);
    }

    #[DataProvider('provideInvalidLimits')]
    public function testInvalidLimitReturnsFailure(string $invalidLimit): void
    {
        $commandTester = $this->createCommandTester();
        $exitCode = $commandTester->execute(['--limit' => $invalidLimit]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('--limit', $commandTester->getDisplay());
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideInvalidLimits(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-3'];
        yield 'non-numeric' => ['abc'];
    }

    private function createCommandTester(): CommandTester
    {
        $kernel = self::$kernel ?? self::bootKernel();
        $application = new Application($kernel);
        $command = $application->find('app:outbox:relay');

        return new CommandTester($command);
    }
}
