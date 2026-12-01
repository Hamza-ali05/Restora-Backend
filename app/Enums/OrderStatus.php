<?php

namespace App\Enums;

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

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Awaiting floor manager',
            self::Accepted => 'Sent to kitchen',
            self::Preparing => 'Preparing your order',
            self::Ready => 'Ready for serving',
            self::Delivered => 'Delivered to table',
            self::Cancelled => 'Cancelled',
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
