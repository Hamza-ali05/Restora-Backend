<?php

namespace App\Enums;

enum InventoryDeductionMode: string
{
    case OnPreparing = 'on_preparing';
    case ManualOnly = 'manual_only';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
