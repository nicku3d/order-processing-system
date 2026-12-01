<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\Order;
use App\Entity\OrderItem;

/**
 * Maps an Order entity into a consistent JSON API response array.
 */
final class OrderResponse
{
    /**
     * @return array{
     *     id: string,
     *     customerName: ?string,
     *     email: ?string,
     *     address: ?string,
     *     items: list<array{productId: int, quantity: int, unitPrice: int, lineTotal: int}>,
     *     totalAmount: int,
     *     currency: string,
     *     status: string,
     *     createdAt: ?string,
     *     updatedAt: ?string,
     * }
     */
    public static function fromEntity(Order $order): array
    {
        return [
            'id' => $order->getId(),
            'customerName' => $order->getCustomerName(),
            'email' => $order->getEmail(),
            'address' => $order->getAddress(),
            'items' => array_values(array_map(
                static fn (OrderItem $item): array => [
                    'productId' => $item->getProductId(),
                    'quantity' => $item->getQuantity(),
                    'unitPrice' => $item->getUnitPrice(),
                    'lineTotal' => $item->getLineTotal(),
                ],
                $order->getItems()->toArray(),
            )),
            'totalAmount' => $order->getTotalAmount(),
            'currency' => $order->getCurrency(),
            'status' => $order->getStatus()->value,
            'createdAt' => $order->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            'updatedAt' => $order->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }
}
