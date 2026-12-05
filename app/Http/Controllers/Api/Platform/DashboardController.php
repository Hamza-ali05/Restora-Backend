<?php

namespace App\Http\Controllers\Api\Platform;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\SubscriptionPayment;
use App\Models\SupportMessage;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DashboardController extends Controller
{
    private const CACHE_TTL_SECONDS = 45;

    public function __invoke(Request $request): JsonResponse
    {
        $range = $this->normalizeRange($request->string('range')->toString());

        $payload = Cache::remember(
            "platform.dashboard.{$range}",
            self::CACHE_TTL_SECONDS,
            fn () => $this->buildPayload($range),
        );

        return response()->json($payload);
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildPayload(string $range): array
    {
        if ($this->supportsFilterWhere()) {
            $tenantStats = Tenant::query()
                ->selectRaw('COUNT(*) as total')
                ->selectRaw('COUNT(*) FILTER (WHERE is_active = true) as active')
                ->selectRaw('COUNT(*) FILTER (WHERE is_active = false) as inactive')
                ->selectRaw('COUNT(*) FILTER (WHERE created_at >= ?) as new_month', [Carbon::now()->startOfMonth()])
                ->selectRaw('COUNT(*) FILTER (WHERE created_at::date = CURRENT_DATE) as today')
                ->first();

            $subscriptionStats = TenantSubscription::query()
                ->withoutGlobalScopes()
                ->toBase()
                ->selectRaw('COUNT(*) FILTER (WHERE status = ?) as active', [SubscriptionStatus::Active->value])
                ->selectRaw('COUNT(*) FILTER (WHERE status = ?) as past_due', [SubscriptionStatus::PastDue->value])
                ->first();

            $operatorStats = User::query()
                ->toBase()
                ->selectRaw(
                    'COUNT(*) FILTER (WHERE role = ?) as platform',
                    [UserRole::PlatformSuperAdmin->value]
                )
                ->selectRaw(
                    'COUNT(*) FILTER (WHERE role IN (?, ?, ?)) as ops',
                    [
                        UserRole::SuperAdmin->value,
                        UserRole::Admin->value,
                        UserRole::Manager->value,
                    ]
                )
                ->first();

            $supportStats = SupportMessage::query()
                ->toBase()
                ->selectRaw("COUNT(*) FILTER (WHERE status = 'new') as new_count")
                ->selectRaw("COUNT(*) FILTER (WHERE status IN ('new', 'read')) as open_count")
                ->selectRaw("COUNT(*) FILTER (WHERE status = 'resolved') as resolved_count")
                ->first();

            $since = now()->subDay();
            $activityStats = ActivityLog::query()
                ->toBase()
                ->where('created_at', '>=', $since)
                ->selectRaw('COUNT(*) as total')
                ->selectRaw("COUNT(*) FILTER (WHERE action = 'auth.failed') as auth_failures")
                ->selectRaw("COUNT(*) FILTER (WHERE action = 'order.sla_breached') as sla_breaches")
                ->first();
        } else {
            $tenantStats = (object) $this->tenantStatsPortable();
            $subscriptionStats = (object) [
                'active' => TenantSubscription::query()
                    ->withoutGlobalScopes()
                    ->where('status', SubscriptionStatus::Active)
                    ->count(),
                'past_due' => TenantSubscription::query()
                    ->withoutGlobalScopes()
                    ->where('status', SubscriptionStatus::PastDue)
                    ->count(),
            ];
            $operatorStats = (object) [
                'platform' => User::query()->where('role', UserRole::PlatformSuperAdmin)->count(),
                'ops' => User::query()->whereIn('role', [
                    UserRole::SuperAdmin,
                    UserRole::Admin,
                    UserRole::Manager,
                ])->count(),
            ];
            $supportStats = (object) [
                'new_count' => SupportMessage::query()->where('status', 'new')->count(),
                'open_count' => SupportMessage::query()->whereIn('status', ['new', 'read'])->count(),
                'resolved_count' => SupportMessage::query()->where('status', 'resolved')->count(),
            ];
            $since = now()->subDay();
            $activityStats = (object) [
                'total' => ActivityLog::query()->where('created_at', '>=', $since)->count(),
                'auth_failures' => ActivityLog::query()
                    ->where('action', 'auth.failed')
                    ->where('created_at', '>=', $since)
                    ->count(),
                'sla_breaches' => ActivityLog::query()
                    ->where('action', 'order.sla_breached')
                    ->where('created_at', '>=', $since)
                    ->count(),
            ];
        }

        $tenantsTotal = (int) ($tenantStats->total ?? 0);
        $tenantsActive = (int) ($tenantStats->active ?? 0);
        $tenantsInReview = (int) ($tenantStats->inactive ?? 0);
        $tenantsNewMonth = (int) ($tenantStats->new_month ?? 0);
        $restaurantsToday = (int) ($tenantStats->today ?? 0);

        $lateBase = SubscriptionPayment::query()
            ->withoutGlobalScopes()
            ->whereIn('status', [PaymentStatus::Late, PaymentStatus::Pending])
            ->where(function ($q) {
                $q->whereNull('paid_at')
                    ->where(function ($inner) {
                        $inner->whereNull('due_at')->orWhere('due_at', '<', now());
                    });
            });

        $lateRow = (clone $lateBase)->toBase()
            ->selectRaw('COUNT(*) as total, COALESCE(SUM(amount), 0) as amount')
            ->first();
        $latePayments = (int) ($lateRow->total ?? 0);
        $lateAmount = (float) ($lateRow->amount ?? 0);

        $activityLast24h = (int) ($activityStats->total ?? 0);
        $queued = $this->queuedJobsCount();
        $failed = $this->failedJobsCount();

        $activity = $this->activitySeries($range);

        $recentTenants = Tenant::query()
            ->with(['users' => fn ($query) => $query
                ->where('role', UserRole::SuperAdmin)
                ->orderBy('created_at')
                ->limit(1)])
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(fn (Tenant $tenant) => $this->recentTenantPayload($tenant))
            ->values()
            ->all();

        $tenantGrowth = $this->monthlySeries(
            Tenant::query()
                ->selectRaw($this->monthKeyExpr().' as month_key, COUNT(*) as total')
                ->where('created_at', '>=', Carbon::now()->subMonths(5)->startOfMonth())
                ->groupBy('month_key')
                ->pluck('total', 'month_key')
                ->all()
        );

        $operatorsPlatform = (int) ($operatorStats->platform ?? 0);
        $operatorsOps = (int) ($operatorStats->ops ?? 0);

        return [
            'stats' => [
                'tenants_total' => $tenantsTotal,
                'tenants_active' => $tenantsActive,
                'tenants_inactive' => $tenantsInReview,
                'tenants_in_review' => $tenantsInReview,
                'tenants_new_month' => $tenantsNewMonth,
                'active_rate' => $tenantsTotal > 0
                    ? round(($tenantsActive / $tenantsTotal) * 100, 1)
                    : 0,
                'operators_total' => $operatorsPlatform + $operatorsOps,
                'operators_platform' => $operatorsPlatform,
                'operators_ops' => $operatorsOps,
                'subscriptions_active' => (int) ($subscriptionStats->active ?? 0),
                'subscriptions_past_due' => (int) ($subscriptionStats->past_due ?? 0),
                'late_payments' => $latePayments,
                'late_payment_amount' => $lateAmount,
                'restaurants_today' => $restaurantsToday,
                'support_new' => (int) ($supportStats->new_count ?? 0),
                'support_open' => (int) ($supportStats->open_count ?? 0),
                'support_resolved' => (int) ($supportStats->resolved_count ?? 0),
                'peak_window' => null,
                'avg_latency_ms' => null,
                'gateway_status' => null,
                'activity_last_24h' => $activityLast24h,
                'auth_failures_24h' => (int) ($activityStats->auth_failures ?? 0),
                'sla_breaches_24h' => (int) ($activityStats->sla_breaches ?? 0),
                'queued_jobs_count' => $queued,
                'failed_jobs_count' => $failed,
            ],
            'charts' => [
                'tenant_growth' => $tenantGrowth,
                'activity' => $activity,
                'activity_range' => $range,
            ],
            'recent_tenants' => $recentTenants,
            'infrastructure' => $this->infrastructureCards($latePayments, $queued, $failed, $activityLast24h),
        ];
    }

    /**
     * @return array{total: int, active: int, inactive: int, new_month: int, today: int}
     */
    protected function tenantStatsPortable(): array
    {
        $monthStart = Carbon::now()->startOfMonth();
        $today = Carbon::today();

        return [
            'total' => Tenant::query()->count(),
            'active' => Tenant::query()->where('is_active', true)->count(),
            'inactive' => Tenant::query()->where('is_active', false)->count(),
            'new_month' => Tenant::query()->where('created_at', '>=', $monthStart)->count(),
            'today' => Tenant::query()->whereDate('created_at', $today)->count(),
        ];
    }

    protected function supportsFilterWhere(): bool
    {
        return DB::connection()->getDriverName() === 'pgsql';
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function infrastructureCards(int $latePayments, ?int $queued, ?int $failed, int $activity24h): array
    {
        return [
            [
                'key' => 'activity',
                'title' => 'Platform activity',
                'status' => $activity24h > 0 ? 'Active' : 'Quiet',
                'tone' => 'ok',
                'detail' => $activity24h.' event(s) in the last 24h',
            ],
            [
                'key' => 'billing',
                'title' => 'Subscription Billing',
                'status' => $latePayments > 0 ? 'Attention' : 'Healthy',
                'tone' => $latePayments > 0 ? 'warn' : 'ok',
                'detail' => $latePayments > 0
                    ? "{$latePayments} late restaurant payment(s)"
                    : 'All restaurant invoices current',
            ],
            [
                'key' => 'jobs',
                'title' => 'Queue / Jobs',
                'status' => $failed === null && $queued === null
                    ? null
                    : (($failed ?? 0) > 0 ? 'Attention' : 'Healthy'),
                'tone' => ($failed ?? 0) > 0 ? 'warn' : 'ok',
                'detail' => $queued === null && $failed === null
                    ? null
                    : 'Queued '.($queued ?? '—').' · Failed '.($failed ?? '—'),
            ],
        ];
    }

    protected function queuedJobsCount(): ?int
    {
        $driver = (string) config('queue.default');
        if ($driver !== 'database') {
            return null;
        }
        if (! Schema::hasTable('jobs')) {
            return null;
        }

        return (int) DB::table('jobs')->count();
    }

    protected function failedJobsCount(): ?int
    {
        if (! Schema::hasTable('failed_jobs')) {
            return null;
        }

        return (int) DB::table('failed_jobs')->count();
    }

    protected function normalizeRange(string $range): string
    {
        return match ($range) {
            '7d', '30d', '12m' => $range,
            default => '24h',
        };
    }

    /**
     * @return list<array{label: string, restaurants: int, subscriptions: int, late_payments: int}>
     */
    protected function activitySeries(string $range): array
    {
        [$points, $buckets] = $this->seriesBuckets($range);

        $from = $buckets[0]['from'];
        $to = $buckets[$points - 1]['to'];

        $restaurantCounts = $this->bucketCounts(
            Tenant::query()->toBase(),
            'created_at',
            $from,
            $to,
            $range,
        );

        $subscriptionCounts = $this->bucketCounts(
            TenantSubscription::query()->withoutGlobalScopes()->toBase(),
            'starts_at',
            $from,
            $to,
            $range,
        );

        $lateCounts = $this->latePaymentBucketCounts($from, $to, $range);

        $series = [];
        foreach ($buckets as $bucket) {
            $key = $bucket['key'];
            $series[] = [
                'label' => $bucket['label'],
                'restaurants' => (int) ($restaurantCounts[$key] ?? 0),
                'subscriptions' => (int) ($subscriptionCounts[$key] ?? 0),
                'late_payments' => (int) ($lateCounts[$key] ?? 0),
            ];
        }

        return $series;
    }

    /**
     * @return array{0: int, 1: list<array{key: string, label: string, from: Carbon, to: Carbon}>}
     */
    protected function seriesBuckets(string $range): array
    {
        $points = match ($range) {
            '7d' => 7,
            '30d' => 30,
            '12m' => 12,
            default => 24,
        };

        $buckets = [];
        for ($i = 0; $i < $points; $i++) {
            if ($range === '24h') {
                $from = Carbon::now()->startOfDay()->addHours($i);
                $to = (clone $from)->addHour();
                $label = sprintf('%02d:00', $i);
                $key = $from->format('Y-m-d H:00:00');
            } elseif ($range === '12m') {
                $from = Carbon::now()->startOfMonth()->subMonths($points - 1 - $i);
                $to = (clone $from)->addMonth();
                $label = $from->format('M');
                $key = $from->format('Y-m-01 00:00:00');
            } else {
                $from = Carbon::now()->startOfDay()->subDays($points - 1 - $i);
                $to = (clone $from)->addDay();
                $label = $range === '7d' ? $from->format('D') : $from->format('M j');
                $key = $from->format('Y-m-d 00:00:00');
            }

            $buckets[] = [
                'key' => $key,
                'label' => $label,
                'from' => $from,
                'to' => $to,
            ];
        }

        return [$points, $buckets];
    }

    /**
     * @param  \Illuminate\Database\Query\Builder  $query
     * @return array<string, int>
     */
    protected function bucketCounts($query, string $column, Carbon $from, Carbon $to, string $range): array
    {
        $trunc = $this->bucketTruncExpr($column, $range);

        return $query
            ->where($column, '>=', $from)
            ->where($column, '<', $to)
            ->selectRaw("{$trunc} as bucket_key, COUNT(*) as total")
            ->groupBy('bucket_key')
            ->pluck('total', 'bucket_key')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /**
     * @return array<string, int>
     */
    protected function latePaymentBucketCounts(Carbon $from, Carbon $to, string $range): array
    {
        $dueTrunc = $this->bucketTruncExpr('due_at', $range);
        $createdTrunc = $this->bucketTruncExpr('created_at', $range);

        $rows = SubscriptionPayment::query()
            ->withoutGlobalScopes()
            ->toBase()
            ->whereIn('status', [PaymentStatus::Late->value, PaymentStatus::Pending->value])
            ->where(function ($q) use ($from, $to) {
                $q->whereBetween('due_at', [$from, $to])
                    ->orWhere(function ($inner) use ($from, $to) {
                        $inner->whereNull('paid_at')
                            ->whereBetween('created_at', [$from, $to]);
                    });
            })
            ->selectRaw(
                "CASE WHEN due_at IS NOT NULL AND due_at >= ? AND due_at < ? THEN {$dueTrunc} ELSE {$createdTrunc} END as bucket_key, COUNT(*) as total",
                [$from, $to]
            )
            ->groupBy('bucket_key')
            ->pluck('total', 'bucket_key')
            ->map(fn ($v) => (int) $v)
            ->all();

        return $rows;
    }

    protected function bucketTruncExpr(string $column, string $range): string
    {
        $driver = DB::connection()->getDriverName();
        $unit = match ($range) {
            '24h' => 'hour',
            '12m' => 'month',
            default => 'day',
        };

        return match ($driver) {
            'pgsql' => match ($unit) {
                'hour' => "to_char(date_trunc('hour', {$column}), 'YYYY-MM-DD HH24:00:00')",
                'month' => "to_char(date_trunc('month', {$column}), 'YYYY-MM-01 00:00:00')",
                default => "to_char(date_trunc('day', {$column}), 'YYYY-MM-DD 00:00:00')",
            },
            'sqlite' => match ($unit) {
                'hour' => "strftime('%Y-%m-%d %H:00:00', {$column})",
                'month' => "strftime('%Y-%m-01 00:00:00', {$column})",
                default => "strftime('%Y-%m-%d 00:00:00', {$column})",
            },
            default => match ($unit) {
                'hour' => "DATE_FORMAT({$column}, '%Y-%m-%d %H:00:00')",
                'month' => "DATE_FORMAT({$column}, '%Y-%m-01 00:00:00')",
                default => "DATE_FORMAT({$column}, '%Y-%m-%d 00:00:00')",
            },
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function recentTenantPayload(Tenant $tenant): array
    {
        $owner = $tenant->users->first();
        $createdAt = $tenant->created_at ? Carbon::parse($tenant->created_at) : null;
        $daysOld = $createdAt?->diffInDays(Carbon::now()) ?? 0;

        if ($tenant->is_active) {
            $status = 'active';
            $status_label = 'Active';
        } elseif ($daysOld <= 14) {
            $status = 'pending_onboarding';
            $status_label = 'Pending Onboarding';
        } else {
            $status = 'pending_verification';
            $status_label = 'Pending Verification';
        }

        return [
            'id' => $tenant->id,
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'email' => $tenant->email,
            'full_address' => $tenant->full_address,
            'location' => $tenant->full_address,
            'logo' => $tenant->logoUrl(),
            'is_active' => $tenant->is_active,
            'url' => $tenant->url(),
            'subdomain' => parse_url($tenant->url(), PHP_URL_HOST) ?: $tenant->slug,
            'type' => $tenant->address_line_1 ?: 'Restaurant',
            'owner_name' => $owner ? $owner->fullName() : $tenant->name,
            'owner_email' => $owner?->email ?? $tenant->email,
            'status' => $status,
            'status_label' => $status_label,
            'created_at' => $tenant->created_at,
            'registered_label' => $createdAt?->format('M j, Y') ?? '—',
        ];
    }

    protected function monthKeyExpr(string $column = 'created_at'): string
    {
        $driver = DB::connection()->getDriverName();

        return match ($driver) {
            'sqlite' => "strftime('%Y-%m', {$column})",
            'pgsql' => "to_char({$column}, 'YYYY-MM')",
            default => "DATE_FORMAT({$column}, '%Y-%m')",
        };
    }

    /**
     * @param  array<string, mixed>  $keyed
     * @return list<array{month: string, label: string, value: float|int}>
     */
    protected function monthlySeries(array $keyed, bool $asFloat = false): array
    {
        $series = [];

        for ($i = 5; $i >= 0; $i--) {
            $date = Carbon::now()->subMonths($i)->startOfMonth();
            $key = $date->format('Y-m');
            $raw = $keyed[$key] ?? 0;
            $series[] = [
                'month' => $key,
                'label' => $date->format('M'),
                'value' => $asFloat ? (float) $raw : (int) $raw,
            ];
        }

        return $series;
    }
}
