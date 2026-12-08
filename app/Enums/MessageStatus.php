<?php

namespace App\Enums;

/**
 * Delivery status. Never regresses: read never goes back to delivered.
 * "failed" only applies while nothing better is known; any later proof of
 * delivery (sent/delivered/read) overrides it.
 */
enum MessageStatus: string
{
    case Pending = 'pending';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Read = 'read';
    case Failed = 'failed';

    /**
     * Maps Evolution statuses (ERROR, PENDING, SERVER_ACK, DELIVERY_ACK, READ, PLAYED).
     */
    public static function fromEvolution(mixed $status): ?self
    {
        return match (is_string($status) ? strtoupper($status) : $status) {
            'ERROR', 0 => self::Failed,
            'PENDING', 1 => self::Pending,
            'SERVER_ACK', 2 => self::Sent,
            'DELIVERY_ACK', 3 => self::Delivered,
            'READ', 'PLAYED', 4, 5 => self::Read,
            default => null,
        };
    }

    public function rank(): int
    {
        return match ($this) {
            self::Pending, self::Failed => 0,
            self::Sent => 1,
            self::Delivered => 2,
            self::Read => 3,
        };
    }

    /**
     * The status to keep when $incoming arrives while the message is $this.
     */
    public function advance(self $incoming): self
    {
        if ($incoming === self::Failed) {
            return $this === self::Pending ? self::Failed : $this;
        }

        return $incoming->rank() > $this->rank() || ($this === self::Failed && $incoming !== self::Pending) ? $incoming : $this;
    }
}
