<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case Cash = 'cash';
    case Card = 'card';
    case Easypaisa = 'easypaisa';
    case Jazzcash = 'jazzcash';
    /** @deprecated Kept for historical orders; prefer Cash. */
    case PayAtTable = 'pay_at_table';

    /**
     * Catalog methods tenants can enable for guests (order matters).
     *
     * @return list<self>
     */
    public static function catalog(): array
    {
        return [
            self::Cash,
            self::Card,
            self::Easypaisa,
            self::Jazzcash,
        ];
    }

    /**
     * @return list<string>
     */
    public static function catalogValues(): array
    {
        return array_map(fn (self $m) => $m->value, self::catalog());
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function label(): string
    {
        return match ($this) {
            self::Cash, self::PayAtTable => 'Cash',
            self::Card => 'Credit/Debit Card',
            self::Easypaisa => 'Easypaisa',
            self::Jazzcash => 'JazzCash',
        };
    }

    public function iconKey(): string
    {
        return match ($this) {
            self::Cash, self::PayAtTable => 'cash',
            self::Card => 'card',
            self::Easypaisa => 'easypaisa',
            self::Jazzcash => 'jazzcash',
        };
    }

    /** Digital / wallet methods settle as paid at place; cash waits for table settlement. */
    public function settlesImmediately(): bool
    {
        return match ($this) {
            self::Cash, self::PayAtTable => false,
            self::Card, self::Easypaisa, self::Jazzcash => true,
        };
    }
}
