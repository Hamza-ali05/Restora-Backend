<?php

namespace App\Enums;

enum EstimateBasis: string
{
    case QueueAssigned = 'queue_assigned';
    case Ordering = 'ordering';
    case Preparing = 'preparing';
    case Dining = 'dining';
    case Overdue = 'overdue';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
