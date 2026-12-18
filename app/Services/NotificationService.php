<?php

namespace App\Services;

use App\Enums\NotificationSeverity;
use App\Enums\NotificationType;
use App\Enums\UserRole;
use App\Models\AppNotification;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class NotificationService
{
    public function __construct(
        protected BroadcastDispatcher $broadcasts,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function notifyUser(
        User $user,
        NotificationType $type,
        string $title,
        ?string $body = null,
        NotificationSeverity $severity = NotificationSeverity::Info,
        array $data = [],
        ?string $dedupeKey = null,
        ?string $orderId = null,
        ?string $tableId = null,
    ): ?AppNotification {
        if (! $user->tenant_id || ! $user->is_active) {
            return null;
        }

        return $this->createRow(
            tenantId: $user->tenant_id,
            userId: $user->id,
            role: null,
            type: $type,
            title: $title,
            body: $body,
            severity: $severity,
            data: $data,
            dedupeKey: $dedupeKey,
            orderId: $orderId,
            tableId: $tableId,
        );
    }

    /**
     * Fan-out to each active user with the given role(s) in the tenant.
     *
     * @param  list<UserRole>|UserRole  $roles
     * @param  array<string, mixed>  $data
     * @return list<AppNotification>
     */
    public function notifyRole(
        string $tenantId,
        UserRole|array $roles,
        NotificationType $type,
        string $title,
        ?string $body = null,
        NotificationSeverity $severity = NotificationSeverity::Info,
        array $data = [],
        ?string $dedupeKeyPrefix = null,
        ?string $orderId = null,
        ?string $tableId = null,
    ): array {
        $roleList = is_array($roles) ? $roles : [$roles];
        $roleValues = array_map(fn (UserRole $r) => $r->value, $roleList);

        $users = User::query()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereIn('role', $roleValues)
            ->get();

        $created = [];
        foreach ($users as $user) {
            $key = $dedupeKeyPrefix !== null
                ? $dedupeKeyPrefix.':user:'.$user->id
                : null;
            $row = $this->notifyUser(
                $user,
                $type,
                $title,
                $body,
                $severity,
                $data,
                $key,
                $orderId,
                $tableId,
            );
            if ($row) {
                $created[] = $row;
            }
        }

        return $created;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function createRow(
        string $tenantId,
        ?string $userId,
        ?UserRole $role,
        NotificationType $type,
        string $title,
        ?string $body,
        NotificationSeverity $severity,
        array $data,
        ?string $dedupeKey,
        ?string $orderId,
        ?string $tableId,
    ): ?AppNotification {
        if ($dedupeKey !== null && $dedupeKey !== '') {
            $existing = AppNotification::query()
                ->where('tenant_id', $tenantId)
                ->where('dedupe_key', $dedupeKey)
                ->first();
            if ($existing) {
                return $existing;
            }
        }

        try {
            return DB::transaction(function () use (
                $tenantId,
                $userId,
                $role,
                $type,
                $title,
                $body,
                $severity,
                $data,
                $dedupeKey,
                $orderId,
                $tableId,
            ) {
                if ($dedupeKey !== null && $dedupeKey !== '') {
                    $existing = AppNotification::query()
                        ->where('tenant_id', $tenantId)
                        ->where('dedupe_key', $dedupeKey)
                        ->lockForUpdate()
                        ->first();
                    if ($existing) {
                        return $existing;
                    }
                }

                $row = AppNotification::query()->create([
                    'tenant_id' => $tenantId,
                    'user_id' => $userId,
                    'role' => $role,
                    'type' => $type,
                    'title' => $title,
                    'body' => $body,
                    'severity' => $severity,
                    'data' => $data ?: null,
                    'order_id' => $orderId,
                    'table_id' => $tableId,
                    'dedupe_key' => $dedupeKey,
                ]);

                $this->broadcasts->notificationCreated($row);

                return $row;
            });
        } catch (QueryException $e) {
            if ($dedupeKey !== null && $dedupeKey !== '' && $this->isUniqueViolation($e)) {
                return AppNotification::query()
                    ->where('tenant_id', $tenantId)
                    ->where('dedupe_key', $dedupeKey)
                    ->first();
            }

            throw $e;
        }
    }

    protected function isUniqueViolation(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? '';
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        // MySQL: 23000 / 1062 — PostgreSQL: 23505
        return $sqlState === '23000'
            || $sqlState === '23505'
            || $driverCode === 1062
            || str_contains($e->getMessage(), 'UNIQUE');
    }

    /**
     * @return LengthAwarePaginator<int, AppNotification>
     */
    public function listForUser(
        User $user,
        int $perPage = 30,
        ?CarbonInterface $from = null,
        ?CarbonInterface $to = null,
        bool $unreadOnly = false,
    ): LengthAwarePaginator {
        return AppNotification::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('user_id', $user->id)
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to))
            ->when($unreadOnly, fn ($q) => $q->whereNull('read_at'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(max(1, min(100, $perPage)));
    }

    public function unreadCount(User $user): int
    {
        return AppNotification::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('user_id', $user->id)
            ->whereNull('read_at')
            ->count();
    }

    public function markRead(AppNotification $notification, User $user): AppNotification
    {
        abort_unless($notification->tenant_id === $user->tenant_id, 404);
        abort_unless($notification->user_id === $user->id, 404);

        if ($notification->read_at === null) {
            $notification->forceFill(['read_at' => now()])->save();
        }

        return $notification->fresh() ?? $notification;
    }

    public function markAllRead(User $user): int
    {
        return AppNotification::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('user_id', $user->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }
}
