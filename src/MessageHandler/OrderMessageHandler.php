<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Enum\OrderStatus;
use App\Message\OrderMessage;
use App\Repository\OrderRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

#[AsMessageHandler]
final class OrderMessageHandler
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly OrderRepository $orderRepository,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(OrderMessage $message): void
    {
        $orderId = $message->getOrderId();
        $order = $this->orderRepository->find($orderId);

        if ($order === null) {
            $this->logger->warning('Order not found for OrderMessage.', [
                'orderId' => $orderId,
            ]);

            throw new UnrecoverableMessageHandlingException(sprintf('Order "%s" not found.', $orderId));
        }

        if ($order->getStatus() === OrderStatus::Processed) {
            $this->logger->info('Order already processed; skipping duplicate delivery', [
                'orderId' => $orderId,
                'status' => $order->getStatus()->value,
            ]);

            return;
        }

        if (!$order->getStatus()->canTransitionTo(OrderStatus::Processed)) {
            $this->logger->warning('Order cannot transition to processed status.', [
                'orderId' => $orderId,
                'status' => $order->getStatus()->value,
            ]);

            throw new UnrecoverableMessageHandlingException(sprintf(
                'Order "%s" in status "%s" cannot transition to "%s".',
                $orderId,
                $order->getStatus()->value,
                OrderStatus::Processed->value,
            ));
        }

        $order->markAsProcessed();
        $this->entityManager->flush();

        $this->logger->info('Order processed', [
            'orderId' => $orderId,
            'version' => $order->getVersion(),
        ]);
    }
}
