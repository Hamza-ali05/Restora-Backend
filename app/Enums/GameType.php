<?php

namespace App\Enums;

enum GameType: string
{
    case Ludo = 'ludo';
    case Chess = 'chess';
    case Snooker = 'snooker';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
