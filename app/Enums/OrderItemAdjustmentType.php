<?php

namespace App\Enums;

enum OrderItemAdjustmentType: string
{
    case Remove = 'remove';
    case Reduce = 'reduce';
    case Add = 'add';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
