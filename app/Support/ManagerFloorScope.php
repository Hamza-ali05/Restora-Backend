<?php

namespace App\Support;

use App\Enums\UserRole;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Floor managers with assigned floors only see those floors' data.
 * Managers with no floors (and non-managers) are unrestricted.
 */
class ManagerFloorScope
{
    /**
     * Floors the user is restricted to; empty means unrestricted.
     *
     * @return list<string>
     */
    public static function ids(?User $user = null): array
    {
        $user ??= request()->user();

        if (! $user instanceof User || $user->role !== UserRole::Manager) {
            return [];
        }

        $ids = is_array($user->floor_ids) ? $user->floor_ids : [];
        if ($ids === [] && is_string($user->floor_id) && $user->floor_id !== '') {
            $ids = [$user->floor_id];
        }

        return array_values(array_unique(array_filter($ids, fn ($id) => is_string($id) && $id !== '')));
    }

    public static function applies(?User $user = null): bool
    {
        return self::ids($user) !== [];
    }

    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     * @return Builder<\Illuminate\Database\Eloquent\Model>
     */
    public static function constrainFloors(Builder $query, ?User $user = null): Builder
    {
        $ids = self::ids($user);
        if ($ids !== []) {
            $query->whereKey($ids);
        }

        return $query;
    }

    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     * @return Builder<\Illuminate\Database\Eloquent\Model>
     */
    public static function constrainDiningTables(Builder $query, ?User $user = null): Builder
    {
        $ids = self::ids($user);
        if ($ids !== []) {
            $query->whereIn('floor_id', $ids);
        }

        return $query;
    }

    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     * @return Builder<\Illuminate\Database\Eloquent\Model>
     */
    public static function constrainOrders(Builder $query, ?User $user = null): Builder
    {
        $ids = self::ids($user);
        if ($ids !== []) {
            $query->whereHas('diningTable', fn (Builder $q) => $q->whereIn('floor_id', $ids));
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
        $ids = self::ids($user);
        if ($ids !== []) {
            $query->where(function (Builder $q) use ($ids): void {
                $q->whereNull('assigned_table_id')
                    ->orWhereHas('assignedTable', fn (Builder $t) => $t->whereIn('floor_id', $ids));
            });
        }

        return $query;
    }

    public static function assertFloorAccessible(Floor $floor, ?User $user = null): void
    {
        $ids = self::ids($user);
        if ($ids !== [] && ! in_array($floor->id, $ids, true)) {
            abort(404);
        }
    }

    public static function assertTableAccessible(DiningTable $table, ?User $user = null): void
    {
        $ids = self::ids($user);
        if ($ids !== [] && ! in_array($table->floor_id, $ids, true)) {
            abort(404);
        }
    }

    public static function assertOrderAccessible(Order $order, ?User $user = null): void
    {
        $ids = self::ids($user);
        if ($ids === []) {
            return;
        }

        $order->loadMissing('diningTable');
        if (! in_array($order->diningTable?->floor_id, $ids, true)) {
            abort(404);
        }
    }

    public static function assertFloorIdAllowed(?string $targetFloorId, ?User $user = null): void
    {
        $ids = self::ids($user);
        if ($ids !== [] && ! in_array($targetFloorId, $ids, true)) {
            abort(403, 'You can only manage resources on your assigned floors.');
        }
    }
}
