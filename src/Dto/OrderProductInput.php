<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Input DTO representing a single product line item in an order creation request.
 */
final class OrderProductInput
{
    #[Assert\NotNull]
    #[Assert\Positive]
    public ?int $id = null;

    #[Assert\NotNull]
    #[Assert\Positive]
    public ?int $quantity = null;

    #[Assert\PositiveOrZero]
    public int $unitPrice = 0;
}
