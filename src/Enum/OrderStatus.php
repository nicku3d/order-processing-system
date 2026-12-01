<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Lifecycle status of an order with explicit allowed state transitions.
 */
enum OrderStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Processed = 'processed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    /**
     * Determine whether transitioning from the current status to $next is permitted.
     */
    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::Pending => in_array($next, [self::Processing, self::Processed, self::Failed, self::Cancelled], true),
            self::Processing => in_array($next, [self::Processed, self::Failed, self::Cancelled], true),
            self::Processed, self::Failed, self::Cancelled => false,
        };
    }

    /**
     * Return true if no further state transitions are permitted from this status.
     */
    public function isTerminal(): bool
    {
        return match ($this) {
            self::Processed, self::Failed, self::Cancelled => true,
            self::Pending, self::Processing => false,
        };
    }
}
