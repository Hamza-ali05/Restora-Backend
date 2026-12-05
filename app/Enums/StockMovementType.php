<?php

namespace App\Enums;

enum StockMovementType: string
{
    case Purchase = 'purchase';
    case Usage = 'usage';
    case Reversal = 'reversal';
    case Waste = 'waste';
    case Adjustment = 'adjustment';
    case Opening = 'opening';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
