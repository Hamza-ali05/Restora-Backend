<?php

namespace App\Support;

use App\Enums\UserRole;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Floor managers with an assigned floor only see that floor's data.
 * Managers with no floor_id (and non-managers) are unrestricted.
 */
class ManagerFloorScope
{
    public static function id(?User $user = null): ?string
    {
        $user ??= request()->user();

        if (! $user instanceof User || $user->role !== UserRole::Manager) {
            return null;
        }

        $floorId = $user->floor_id;

        return is_string($floorId) && $floorId !== '' ? $floorId : null;
    }

    public static function applies(?User $user = null): bool
    {
        return self::id($user) !== null;
    }

    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     * @return Builder<\Illuminate\Database\Eloquent\Model>
     */
    public static function constrainFloors(Builder $query, ?User $user = null): Builder
    {
        $floorId = self::id($user);
        if ($floorId) {
            $query->whereKey($floorId);
        }

        return $query;
    }

    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     * @return Builder<\Illuminate\Database\Eloquent\Model>
     */
    public static function constrainDiningTables(Builder $query, ?User $user = null): Builder
    {
        $floorId = self::id($user);
        if ($floorId) {
            $query->where('floor_id', $floorId);
        }

        return $query;
    }

    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     * @return Builder<\Illuminate\Database\Eloquent\Model>
     */
    public static function constrainOrders(Builder $query, ?User $user = null): Builder
    {
        $floorId = self::id($user);
        if ($floorId) {
            $query->whereHas('diningTable', fn (Builder $q) => $q->where('floor_id', $floorId));
        }

        return $query;
    }

    /**
     * Waiting (unassigned) entries stay visible; assigned entries are floor-scoped.
     *
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     * @return Builder<\Illuminate\Database\Eloquent\Model>
     */
    public static function constrainQueueEntries(Builder $query, ?User $user = null): Builder
    {
        $floorId = self::id($user);
        if ($floorId) {
            $query->where(function (Builder $q) use ($floorId): void {
                $q->whereNull('assigned_table_id')
                    ->orWhereHas('assignedTable', fn (Builder $t) => $t->where('floor_id', $floorId));
            });
        }

        return $query;
    }

    public static function assertFloorAccessible(Floor $floor, ?User $user = null): void
    {
        $floorId = self::id($user);
        if ($floorId && $floor->id !== $floorId) {
            abort(404);
        }
    }

    public static function assertTableAccessible(DiningTable $table, ?User $user = null): void
    {
        $floorId = self::id($user);
        if ($floorId && $table->floor_id !== $floorId) {
            abort(404);
        }
    }

    public static function assertOrderAccessible(Order $order, ?User $user = null): void
    {
        $floorId = self::id($user);
        if (! $floorId) {
            return;
        }

        $order->loadMissing('diningTable');
        if ($order->diningTable?->floor_id !== $floorId) {
            abort(404);
        }
    }

    public static function assertFloorIdAllowed(?string $targetFloorId, ?User $user = null): void
    {
        $floorId = self::id($user);
        if ($floorId && $targetFloorId !== $floorId) {
            abort(403, 'You can only manage resources on your assigned floor.');
        }
    }
}
