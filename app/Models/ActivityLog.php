<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ActivityLog extends Model
{
    use HasUuids;

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'actor_id',
        'actor_role',
        'actor_name',
        'action',
        'subject_type',
        'subject_id',
        'subject_label',
        'severity',
        'ip',
        'user_agent',
        'properties',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'properties' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Activity logs are append-only and cannot be updated.');
        });

        static::deleting(function () {
            throw new LogicException('Activity logs are append-only and cannot be deleted via Eloquent.');
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * @return list<string>
     */
    public static function securityActions(): array
    {
        return [
            'auth.login',
            'auth.failed',
            'auth.logout',
            'staff.created',
            'staff.updated',
            'staff.deleted',
            'staff.invite_sent',
            'staff.invite_resent',
            'staff.invite_revoked',
            'staff.invite_accepted',
            'tenant.activated',
            'tenant.deactivated',
            'tenant.deleted',
        ];
    }

    public function isSecurityEvent(): bool
    {
        if (in_array($this->action, self::securityActions(), true)) {
            return true;
        }

        return str_starts_with($this->action, 'staff.invite_');
    }

    /**
     * Hard delete used only by the prune command (bypasses Eloquent deleting guard).
     */
    public static function forcePruneIds(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        return static::query()->getQuery()->whereIn('id', $ids)->delete();
    }
}
