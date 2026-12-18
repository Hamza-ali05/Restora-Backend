<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Contracts\ActivityRecorder;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Activity\ActivityLogQuery;
use App\Services\Activity\ActivityPdfExporter;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ActivityController extends Controller
{
    public function __construct(
        protected ActivityLogQuery $query,
        protected ActivityPdfExporter $pdfs,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = TenantContext::id();
        abort_unless($tenantId, 404);

        $builder = $this->query->base($tenantId);
        $this->query->applyFilters($builder, $request);
        $this->query->applyRoleVisibility($builder, $user);

        $perPage = max(1, min(100, (int) $request->integer('per_page', 20)));
        $page = $builder->paginate($perPage);

        return response()->json([
            'data' => collect($page->items())->map(fn (ActivityLog $log) => $this->query->serialize($log))->values(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'from' => $page->firstItem(),
            'to' => $page->lastItem(),
        ]);
    }

    public function show(Request $request, ActivityLog $activityLog): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($activityLog->tenant_id === TenantContext::id(), 404);

        if ($user->role === UserRole::Admin) {
            abort_if(str_starts_with($activityLog->action, 'auth.'), 404);
            abort_if(str_starts_with($activityLog->action, 'staff.invite_'), 404);
        }

        return response()->json(['activity' => $this->query->serialize($activityLog)]);
    }

    public function summary(Request $request): JsonResponse
    {
        $tenantId = TenantContext::id();
        abort_unless($tenantId, 404);

        $hours = max(1, min(168, (int) $request->integer('hours', 24)));
        $from = now()->subHours($hours);

        /** @var User $user */
        $user = $request->user();
        $builder = ActivityLog::query()->where('tenant_id', $tenantId)->where('created_at', '>=', $from);
        $this->query->applyRoleVisibility($builder, $user);

        $rows = (clone $builder)->get(['action', 'created_at']);
        $byGroup = [];
        $byHour = [];
        foreach ($rows as $row) {
            $group = str_contains($row->action, '.') ? explode('.', $row->action, 2)[0] : $row->action;
            $byGroup[$group] = ($byGroup[$group] ?? 0) + 1;
            $bucket = optional($row->created_at)?->format('Y-m-d H:00') ?? 'unknown';
            $byHour[$bucket] = ($byHour[$bucket] ?? 0) + 1;
        }
        ksort($byHour);

        $staff = User::query()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where('role', '!=', UserRole::SuperAdmin)
            ->get(['id', 'first_name', 'last_name', 'role', 'updated_at']);

        $lastLogins = ActivityLog::query()
            ->where('tenant_id', $tenantId)
            ->where('action', 'auth.login')
            ->whereNotNull('actor_id')
            ->orderByDesc('created_at')
            ->get(['actor_id', 'created_at'])
            ->unique('actor_id')
            ->keyBy('actor_id');

        $staffLastSeen = $staff->map(function (User $u) use ($lastLogins) {
            $loginAt = $lastLogins->get($u->id)?->created_at;

            return [
                'id' => $u->id,
                'name' => $u->fullName(),
                'role' => $u->role instanceof \BackedEnum ? $u->role->value : (string) $u->role,
                'last_seen_at' => $loginAt,
            ];
        })->values();

        return response()->json([
            'hours' => $hours,
            'by_action_group' => $byGroup,
            'by_hour' => $byHour,
            'staff_last_seen' => $staffLastSeen,
            'total' => $rows->count(),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = TenantContext::id();
        abort_unless($tenantId, 404);

        $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);

        $from = $request->date('from')->startOfDay();
        $to = $request->date('to')->endOfDay();
        abort_if($from->diffInDays($to) > 31, 422, 'Export range cannot exceed 31 days.');

        $builder = $this->query->base($tenantId);
        $this->query->applyFilters($builder, $request);
        $this->query->applyRoleVisibility($builder, $user);
        $builder->whereBetween('created_at', [$from, $to]);

        $filename = 'activity-'.$from->toDateString().'_'.$to->toDateString().'.csv';

        return response()->streamDownload(function () use ($builder) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['id', 'created_at', 'action', 'actor_name', 'actor_role', 'subject_label', 'severity', 'ip']);
            $builder->orderBy('created_at')->orderBy('id')->chunk(200, function ($chunk) use ($out) {
                foreach ($chunk as $log) {
                    fputcsv($out, [
                        $log->id,
                        optional($log->created_at)?->toIso8601String(),
                        $log->action,
                        $log->actor_name,
                        $log->actor_role,
                        $log->subject_label,
                        $log->severity,
                        $log->ip,
                    ]);
                }
            });
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    public function exportPdf(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = TenantContext::id();
        abort_unless($tenantId, 404);

        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        // Dates are optional: applyFilters() narrows by from/to only when supplied.
        $from = $request->filled('from') ? $request->date('from')->startOfDay() : null;
        $to = $request->filled('to') ? $request->date('to')->endOfDay() : null;

        $builder = $this->query->base($tenantId);
        $this->query->applyFilters($builder, $request);
        $this->query->applyRoleVisibility($builder, $user);
        app(ActivityRecorder::class)->record('activity.exported', null, [
            'from' => $from?->toDateString(),
            'to' => $to?->toDateString(),
        ]);

        return $this->pdfs->download($builder, $from, $to, 'Activity history', showTenant: false);
    }
}
