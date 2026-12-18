<?php

namespace App\Services\Activity;

use App\Contracts\ActivityRecorder;
use App\Enums\NotificationSeverity;
use App\Enums\NotificationType;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Models\User;
use App\Services\BroadcastDispatcher;
use App\Services\NotificationService;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DatabaseActivityRecorder implements ActivityRecorder
{
    /** @var list<string> */
    protected const META_KEYS = [
        'severity',
        'tenant_id',
        'actor_id',
        'actor_role',
        'actor_name',
        'subject_label',
        'subject_type',
        'subject_id',
        'ip',
        'user_agent',
        'broadcast',
        'properties',
    ];

    public function __construct(
        protected BroadcastDispatcher $broadcasts,
    ) {}

    /**
     * @param  array<string, mixed>  $meta
     */
    public function record(string $action, ?Model $subject = null, array $meta = []): void
    {
        $properties = [];
        if (isset($meta['properties']) && is_array($meta['properties'])) {
            $properties = $meta['properties'];
        }
        foreach ($meta as $key => $value) {
            if (in_array($key, self::META_KEYS, true)) {
                continue;
            }
            $properties[$key] = $value;
        }
        $properties = $this->redact($properties);

        $actor = Auth::user();
        $actorId = $meta['actor_id'] ?? ($actor instanceof User ? $actor->id : null);
        $actorRole = $meta['actor_role']
            ?? ($actor instanceof User
                ? ($actor->role instanceof \BackedEnum ? $actor->role->value : (string) $actor->role)
                : null);
        $actorName = $meta['actor_name']
            ?? ($actor instanceof User ? $actor->fullName() : null);

        $tenantId = array_key_exists('tenant_id', $meta)
            ? $meta['tenant_id']
            : ($subject?->getAttribute('tenant_id') ?? TenantContext::id());

        $row = [
            'tenant_id' => $tenantId,
            'actor_id' => $actorId,
            'actor_role' => $actorRole,
            'actor_name' => $actorName,
            'action' => $action,
            'subject_type' => $subject ? $subject::class : ($meta['subject_type'] ?? null),
            'subject_id' => $subject?->getKey() ?? ($meta['subject_id'] ?? null),
            'subject_label' => $meta['subject_label'] ?? ($subject ? $this->subjectLabel($subject) : null),
            'severity' => (string) ($meta['severity'] ?? $this->defaultSeverity($action)),
            'ip' => $meta['ip'] ?? request()?->ip(),
            'user_agent' => $meta['user_agent'] ?? request()?->userAgent(),
            'properties' => $properties === [] ? null : $properties,
            'created_at' => now(),
        ];

        $persist = function () use ($row, $meta) {
            /** @var ActivityLog $log */
            $log = ActivityLog::query()->create($row);

            if (($meta['broadcast'] ?? true) && $log->tenant_id) {
                $this->broadcasts->activityRecorded([
                    'tenant_id' => $log->tenant_id,
                    'id' => $log->id,
                    'action' => $log->action,
                    'actor_name' => $log->actor_name,
                    'subject_label' => $log->subject_label,
                    'severity' => $log->severity,
                    'created_at' => optional($log->created_at)?->toIso8601String(),
                ]);
            }

            if ($log->tenant_id) {
                $this->notifyBell($log);
            }
        };

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($persist);

            return;
        }

        $persist();
    }

    /**
     * Actions that already raise their own dedicated bell notification (or are noise).
     *
     * @var list<string>
     */
    protected const BELL_SKIP = [
        'order.placed',
        'order.ready',
        'order.sla_breached',
        'order.sla_escalated',
        'order.item_added',
        'order.item_removed',
        'complaint.created',
    ];

    /**
     * Fan a tenant activity out to the bell of every role allowed to see that module.
     */
    protected function notifyBell(ActivityLog $log): void
    {
        $action = (string) $log->action;
        if (in_array($action, self::BELL_SKIP, true) || str_starts_with($action, 'auth.') || str_starts_with($action, 'tenant.')) {
            return;
        }

        // Activity bell follows the staff hierarchy:
        //  - super admin sees everyone's work (admins, managers, other staff);
        //  - admin sees work done by managers and roles below (not super admins or other admins);
        //  - managers and below get no activity feed (only their dedicated order alerts).
        $actorRole = UserRole::tryFrom((string) $log->actor_role);
        $roles = [UserRole::SuperAdmin];
        $adminSees = ! str_starts_with($action, 'sales.')
            && ! in_array($actorRole, [UserRole::SuperAdmin, UserRole::Admin, UserRole::PlatformSuperAdmin], true);
        if ($adminSees) {
            $roles[] = UserRole::Admin;
        }

        $severity = NotificationSeverity::tryFrom((string) $log->severity) ?? NotificationSeverity::Info;
        $body = collect([$log->subject_label, $log->actor_name ? 'by '.$log->actor_name : null])
            ->filter()
            ->implode(' · ');

        $recipients = User::query()
            ->where('tenant_id', $log->tenant_id)
            ->where('is_active', true)
            ->whereIn('role', array_map(fn (UserRole $r) => $r->value, $roles))
            ->when($log->actor_id, fn ($q) => $q->whereKeyNot($log->actor_id))
            ->get();

        try {
            foreach ($recipients as $recipient) {
                app(NotificationService::class)->notifyUser(
                    $recipient,
                    NotificationType::Activity,
                    Str::headline(str_replace('.', ' ', $action)),
                    $body !== '' ? $body : null,
                    $severity,
                    [
                        'action' => $action,
                        'subject_type' => $log->subject_type ? class_basename($log->subject_type) : null,
                        'subject_id' => $log->subject_id,
                        'actor_role' => $log->actor_role,
                    ],
                    null,
                    $log->subject_type === Order::class ? (string) $log->subject_id : null,
                );
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    protected function defaultSeverity(string $action): string
    {
        return match (true) {
            str_contains($action, 'sla_escalated') => 'critical',
            str_contains($action, 'sla_breached') => 'warning',
            $action === 'auth.failed' => 'warning',
            $action === 'tenant.deleted' => 'critical',
            default => 'info',
        };
    }

    protected function subjectLabel(Model $subject): ?string
    {
        foreach (['order_number', 'label', 'name', 'code', 'title', 'email'] as $attr) {
            $value = $subject->getAttribute($attr);
            if (is_string($value) && $value !== '') {
                return mb_substr($value, 0, 160);
            }
        }

        return class_basename($subject).' #'.(string) $subject->getKey();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function redact(array $input): array
    {
        $out = [];
        foreach ($input as $key => $value) {
            $name = is_string($key) ? $key : (string) $key;
            if (preg_match('/password|token|secret|authorization|cookie|guest_token|queue_token|remember/i', $name)) {
                $out[$name] = '[redacted]';

                continue;
            }
            if (is_array($value)) {
                $out[$name] = $this->redact($value);

                continue;
            }
            $out[$name] = $value;
        }

        return $out;
    }
}
