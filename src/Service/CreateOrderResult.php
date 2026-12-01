<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Order;

/**
 * Value object returned by OrderService::createOrder indicating whether a new order was created.
 */
final readonly class CreateOrderResult
{
    public function __construct(
        public Order $order,
        public bool $created,
    ) {
    }
}
