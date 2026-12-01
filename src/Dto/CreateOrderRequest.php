<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Input DTO for creating an order via POST /api/orders.
 */
final class CreateOrderRequest
{
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    public string $customerName = '';

    #[Assert\NotBlank]
    #[Assert\Email]
    #[Assert\Length(max: 255)]
    public string $email = '';

    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    public string $address = '';

    #[Assert\NotBlank]
    #[Assert\Regex(pattern: '/^[A-Z]{3}$/')]
    public string $currency = 'USD';

    /**
     * @var list<OrderProductInput>
     */
    #[Assert\NotNull]
    #[Assert\Count(min: 1, max: 100)]
    #[Assert\Valid]
    public array $products = [];
}
