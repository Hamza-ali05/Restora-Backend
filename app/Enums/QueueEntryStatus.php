<?php

namespace App\Enums;

enum QueueEntryStatus: string
{
    case Waiting = 'waiting';
    case Assigned = 'assigned';
    case Seated = 'seated';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
    case NoShow = 'no_show';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * @return list<string>
     */
    public static function activeValues(): array
    {
        return [
            self::Waiting->value,
            self::Assigned->value,
        ];
    }

    public function isActive(): bool
    {
        return in_array($this->value, self::activeValues(), true);
    }
}
