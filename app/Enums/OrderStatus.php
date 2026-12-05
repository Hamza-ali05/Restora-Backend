<?php

namespace App\Enums;

use App\Models\Order;

enum OrderStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Preparing = 'preparing';
    case Ready = 'ready';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function label(?Order $order = null): string
    {
        return match ($this) {
            self::Pending => 'Awaiting confirmation',
            self::Accepted => 'Order confirmed',
            self::Preparing => 'Kitchen preparing',
            self::Ready => 'Ready for serving',
            self::Delivered => 'Delivered to table',
            self::Cancelled => $order?->rejection_reason_code
                ? 'Unapproved'
                : 'Cancelled',
        };
    }

    public function estimatedMinutes(): int
    {
        return match ($this) {
            self::Pending => 2,
            self::Accepted => 3,
            self::Preparing => 18,
            self::Ready => 5,
            self::Delivered, self::Cancelled => 0,
        };
    }
}
