<?php

namespace App\Support;

use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Broadcasting\PrivateChannel;

final class TenantChannels
{
    public static function role(string $tenantId, string $role): PrivateChannel
    {
        return new PrivateChannel('tenant.'.$tenantId.'.role.'.$role);
    }

    public static function user(string $tenantId, string $userId): PrivateChannel
    {
        return new PrivateChannel('tenant.'.$tenantId.'.user.'.$userId);
    }

    public static function floor(string $tenantId): PrivateChannel
    {
        return new PrivateChannel('tenant.'.$tenantId.'.floor');
    }

    public static function staff(string $tenantId): PresenceChannel
    {
        return new PresenceChannel('tenant.'.$tenantId.'.staff');
    }

    public static function guestTable(string $tableSessionId): PrivateChannel
    {
        return new PrivateChannel('guest.table.'.$tableSessionId);
    }

    public static function guestQueue(string $queueToken): PrivateChannel
    {
        return new PrivateChannel('guest.queue.'.$queueToken);
    }

    public static function guestGame(string $gameId): PrivateChannel
    {
        return new PrivateChannel('guest.game.'.$gameId);
    }

    /**
     * @return list<PrivateChannel>
     */
    public static function staffBoards(string $tenantId): array
    {
        return [
            self::floor($tenantId),
        ];
    }
}