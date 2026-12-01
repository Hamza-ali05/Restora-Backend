<?php

namespace App\Enums;

enum UserRole: string
{
    case PlatformSuperAdmin = 'platform_super_admin';
    case SuperAdmin = 'super_admin';
    case Admin = 'admin';
    case Manager = 'manager';
    case Kitchen = 'kitchen';
    case Waiter = 'waiter';
    case Customer = 'customer';

    public function label(): string
    {
        return match ($this) {
            self::PlatformSuperAdmin => 'Platform Super Admin',
            self::SuperAdmin => 'Super Admin',
            self::Admin => 'Admin',
            self::Manager => 'Manager',
            self::Kitchen => 'Kitchen Staff',
            self::Waiter => 'Waiter',
            self::Customer => 'Customers',
        };
    }

    public function isPlatformRole(): bool
    {
        return $this === self::PlatformSuperAdmin;
    }

    public function isTenantRole(): bool
    {
        return ! $this->isPlatformRole();
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
