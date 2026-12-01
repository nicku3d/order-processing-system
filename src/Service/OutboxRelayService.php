<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\OutboxEvent;
use App\Message\OrderMessage;
use App\Repository\OutboxEventRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Relays unpublished transactional outbox events onto the Messenger bus.
 */
final class OutboxRelayService
{
    public function __construct(
        private readonly OutboxEventRepository $outboxEventRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Dispatch a single outbox event and persist its publish or failure state.
     */
    public function publishEvent(OutboxEvent $event): bool
    {
        try {
            $this->bus->dispatch(new OrderMessage($event->getOrderId()));
            $event->markPublished();
            $this->entityManager->flush();

            $this->logger->info('Outbox event published.', [
                'eventId' => $event->getId(),
                'orderId' => $event->getOrderId(),
                'eventType' => $event->getEventType(),
            ]);

            return true;
        } catch (\Throwable $e) {
            $event->recordFailure($e->getMessage());
            $this->entityManager->flush();

            $this->logger->error('Failed to publish outbox event.', [
                'eventId' => $event->getId(),
                'orderId' => $event->getOrderId(),
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Relay up to $limit unpublished outbox events and return the number published.
     */
    public function relayPending(int $limit = 100): int
    {
        $events = $this->outboxEventRepository->findUnpublished($limit);
        $publishedCount = 0;

        foreach ($events as $event) {
            if ($this->publishEvent($event)) {
                $publishedCount++;
            }
        }

        return $publishedCount;
    }
}
