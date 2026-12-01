<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Order;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Enforces owner and admin authorization rules on Order resources.
 */
final class OrderAuthorizationChecker
{
    public function assertCanView(Order $order, ApiUser $user): void
    {
        $this->assertOwnerOrAdmin($order, $user);
    }

    public function assertCanCancel(Order $order, ApiUser $user): void
    {
        $this->assertOwnerOrAdmin($order, $user);
    }

    private function assertOwnerOrAdmin(Order $order, ApiUser $user): void
    {
        if (!$user->isAdmin() && $order->getOwnerId() !== $user->id) {
            throw new AccessDeniedHttpException('Access denied');
        }
    }
}
