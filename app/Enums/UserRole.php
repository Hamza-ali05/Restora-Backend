<?php

namespace App\Enums;

/**
 * Staff and platform roles. Tenant restaurant owner is `super_admin` (not a legacy tenant_owner label).
 *
 * `customer` is reserved and must never be assigned to staff accounts via API or seeders.
 * Live restaurant guests are anonymous table sessions (`guest_token`), not User rows.
 *
 * `kitchen` and `waiter` are record-only workforce roles: they can be stored on the team
 * roster but must never sign in or use authenticated product surfaces.
 */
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
     * Roles that may authenticate and use Restora consoles.
     */
    public function canSignIn(): bool
    {
        return match ($this) {
            self::Kitchen, self::Waiter, self::Customer => false,
            default => true,
        };
    }

    /**
     * @return list<self>
     */
    public static function recordOnlyRoles(): array
    {
        return [self::Kitchen, self::Waiter];
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
