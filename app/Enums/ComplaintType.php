<?php

namespace App\Enums;

enum ComplaintType: string
{
    case FoodQuality = 'food_quality';
    case WrongItem = 'wrong_item';
    case Delay = 'delay';
    case Service = 'service';
    case Billing = 'billing';
    case Cleanliness = 'cleanliness';
    case Other = 'other';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
