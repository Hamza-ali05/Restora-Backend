<?php

use App\Enums\SessionStatus;
use App\Enums\UserRole;
use App\Models\GamePlayer;
use App\Models\QueueEntry;
use App\Models\TableSession;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('tenant.{tenantId}.role.{role}', function (User $user, string $tenantId, string $role) {
    if (! $user->is_active || (string) $user->tenant_id !== $tenantId) {
        return false;
    }

    $userRole = $user->role instanceof UserRole ? $user->role->value : (string) $user->role;

    return $userRole === $role;
});

Broadcast::channel('tenant.{tenantId}.user.{userId}', function (User $user, string $tenantId, string $userId) {
    return $user->is_active
        && (string) $user->tenant_id === $tenantId
        && (string) $user->id === $userId;
});

Broadcast::channel('tenant.{tenantId}.floor', function (User $user, string $tenantId) {
    return $user->is_active
        && (string) $user->tenant_id === $tenantId
        && in_array($user->role, [UserRole::Manager, UserRole::Admin, UserRole::SuperAdmin], true);
});

Broadcast::channel('tenant.{tenantId}.staff', function (User $user, string $tenantId) {
    if (! $user->is_active || (string) $user->tenant_id !== $tenantId) {
        return false;
    }

    if (
        ! $user->role instanceof UserRole
        || ! $user->role->isTenantRole()
        || ! $user->role->canSignIn()
    ) {
        return false;
    }

    return [
        'id' => $user->id,
        'name' => $user->fullName(),
        'role' => $user->role->value,
    ];
});

Broadcast::channel('guest.table.{tableSessionId}', function (?User $user, string $tableSessionId) {
    unset($user);

    $tenantId = TenantContext::id();
    if (! $tenantId) {
        return false;
    }

    $token = (string) (request()->header('X-Guest-Token')
        ?? request()->input('guest_token')
        ?? '');

    if ($token === '') {
        return false;
    }

    $session = TableSession::query()
        ->whereKey($tableSessionId)
        ->where('tenant_id', $tenantId)
        ->where('guest_token', $token)
        ->first();

    if (! $session) {
        return false;
    }

    $status = $session->status instanceof SessionStatus
        ? $session->status
        : SessionStatus::from((string) $session->status);

    return $status->isActive();
});

Broadcast::channel('guest.queue.{queueToken}', function (?User $user, string $queueToken) {
    unset($user);

    $tenantId = TenantContext::id();
    if (! $tenantId || $queueToken === '') {
        return false;
    }

    $headerToken = (string) (request()->header('X-Queue-Token')
        ?? request()->input('queue_token')
        ?? $queueToken);

    return QueueEntry::query()
        ->where('tenant_id', $tenantId)
        ->where('queue_token', $queueToken)
        ->where('queue_token', $headerToken)
        ->exists();
});

Broadcast::channel('guest.game.{gameId}', function (?User $user, string $gameId) {
    unset($user);

    $tenantId = TenantContext::id();
    if (! $tenantId || $gameId === '') {
        return false;
    }

    $token = (string) (request()->header('X-Guest-Token')
        ?? request()->input('guest_token')
        ?? '');

    if ($token === '') {
        return false;
    }

    $session = TableSession::query()
        ->where('tenant_id', $tenantId)
        ->where('guest_token', $token)
        ->active()
        ->orderByDesc('opened_at')
        ->first();

    if (! $session) {
        return false;
    }

    return GamePlayer::query()
        ->where('game_id', $gameId)
        ->where('table_session_id', $session->id)
        ->exists();
});
