<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case PayAtTable = 'pay_at_table';
    case Card = 'card';
    case Cash = 'cash';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
