<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\CreateOrderRequest;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\OutboxEvent;
use App\Repository\OrderRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Application service coordinating transactional order creation, outbox recording, and cancellation.
 */
final class OrderService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly OrderRepository $orderRepository,
        private readonly OutboxRelayService $outboxRelayService,
    ) {
    }

    public function createOrder(
        CreateOrderRequest $dto,
        string $ownerId = 'anonymous',
        ?string $idempotencyKey = null,
    ): CreateOrderResult {
        if ($idempotencyKey !== null) {
            $existing = $this->orderRepository->findOneByOwnerAndIdempotencyKey($ownerId, $idempotencyKey);
            if ($existing !== null) {
                return new CreateOrderResult($existing, false);
            }
        }

        /** @var array{0: Order, 1: OutboxEvent} $persisted */
        $persisted = $this->entityManager->wrapInTransaction(function () use ($dto, $ownerId, $idempotencyKey): array {
            $order = new Order();
            $order->setCustomerName($dto->customerName);
            $order->setEmail($dto->email);
            $order->setAddress($dto->address);
            $order->setCurrency($dto->currency);
            $order->setOwnerId($ownerId);
            $order->setIdempotencyKey($idempotencyKey);

            foreach ($dto->products as $product) {
                $order->addItem(new OrderItem(
                    $order,
                    (int) $product->id,
                    (int) $product->quantity,
                    $product->unitPrice,
                ));
            }

            $outboxEvent = new OutboxEvent($order->getId(), 'order.created', [
                'orderId' => $order->getId(),
                'ownerId' => $ownerId,
                'totalAmount' => $order->getTotalAmount(),
                'currency' => $order->getCurrency(),
            ]);

            $this->entityManager->persist($order);
            $this->entityManager->persist($outboxEvent);

            return [$order, $outboxEvent];
        });

        [$order, $outboxEvent] = $persisted;

        // Best-effort immediate dispatch; if broker fails, outbox event remains unpublished for relay retry.
        $this->outboxRelayService->publishEvent($outboxEvent);

        return new CreateOrderResult($order, true);
    }

    public function cancelOrder(Order $order): Order
    {
        $order->cancel();
        $this->entityManager->flush();

        return $order;
    }
}
