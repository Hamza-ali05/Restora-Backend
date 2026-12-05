<?php

namespace App\Enums;

enum SessionStatus: string
{
    case Open = 'open';
    case Ordering = 'ordering';
    case Preparing = 'preparing';
    case Dining = 'dining';
    case Closing = 'closing';
    case Closed = 'closed';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Statuses that still occupy a table.
     *
     * @return list<string>
     */
    public static function activeValues(): array
    {
        return array_values(array_filter(
            self::values(),
            fn (string $value) => $value !== self::Closed->value,
        ));
    }

    public function isActive(): bool
    {
        return $this !== self::Closed;
    }

    public function allowsOrdering(): bool
    {
        return in_array($this, [
            self::Open,
            self::Ordering,
            self::Preparing,
            self::Dining,
        ], true);
    }
}
