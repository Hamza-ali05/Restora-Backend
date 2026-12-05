<?php

namespace App\Enums;

enum SessionCloseReason: string
{
    case Paid = 'paid';
    case Left = 'left';
    case ManagerClosed = 'manager_closed';
    case Expired = 'expired';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
