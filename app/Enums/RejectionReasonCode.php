<?php

namespace App\Enums;

enum RejectionReasonCode: string
{
    case OutOfStock = 'out_of_stock';
    case KitchenBusy = 'kitchen_busy';
    case InvalidOrder = 'invalid_order';
    case Duplicate = 'duplicate';
    case Other = 'other';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
