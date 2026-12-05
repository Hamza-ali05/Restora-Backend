<?php

namespace App\Enums;

enum GameScope: string
{
    case SameTable = 'same_table';
    case AnyTable = 'any_table';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
