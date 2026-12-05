<?php

namespace App\Http\Controllers\Api\Platform;

use App\Enums\ComplaintStatus;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Complaint;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\Activity\ActivityLogQuery;
use App\Services\Activity\ActivityPdfExporter;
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
        $builder = $this->query->base($request->input('tenant_id'));
        $this->query->applyFilters($builder, $request);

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

    public function export(Request $request): StreamedResponse
    {
        $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'tenant_id' => ['nullable', 'uuid'],
        ]);

        $from = $request->date('from')->startOfDay();
        $to = $request->date('to')->endOfDay();
        abort_if($from->diffInDays($to) > 31, 422, 'Export range cannot exceed 31 days.');

        $builder = $this->query->base($request->input('tenant_id'));
        $this->query->applyFilters($builder, $request);
        $builder->whereBetween('created_at', [$from, $to]);

        $filename = 'platform-activity-'.$from->toDateString().'_'.$to->toDateString().'.csv';

        return response()->streamDownload(function () use ($builder) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['id', 'tenant_id', 'created_at', 'action', 'actor_name', 'subject_label', 'severity']);
            $builder->orderBy('created_at')->orderBy('id')->chunk(200, function ($chunk) use ($out) {
                foreach ($chunk as $log) {
                    fputcsv($out, [
                        $log->id,
                        $log->tenant_id,
                        optional($log->created_at)?->toIso8601String(),
                        $log->action,
                        $log->actor_name,
                        $log->subject_label,
                        $log->severity,
                    ]);
                }
            });
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    public function exportPdf(Request $request): Response
    {
        $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'tenant_id' => ['nullable', 'uuid'],
        ]);

        $from = $request->date('from')->startOfDay();
        $to = $request->date('to')->endOfDay();
        abort_if($from->diffInDays($to) > 31, 422, 'Export range cannot exceed 31 days.');

        $builder = $this->query->base($request->input('tenant_id'));
        $this->query->applyFilters($builder, $request);
        $builder->whereBetween('created_at', [$from, $to]);

        return $this->pdfs->download($builder, $from, $to, 'Platform activity', showTenant: true);
    }

    public function tenantsHealth(): JsonResponse
    {
        $today = now()->startOfDay();

        $tenants = Tenant::query()->orderBy('name')->get(['id', 'name', 'slug', 'is_active']);

        $ordersToday = Order::query()
            ->where('created_at', '>=', $today)
            ->selectRaw('tenant_id, count(*) as c')
            ->groupBy('tenant_id')
            ->pluck('c', 'tenant_id');

        $slaToday = ActivityLog::query()
            ->where('action', 'order.sla_breached')
            ->where('created_at', '>=', $today)
            ->selectRaw('tenant_id, count(*) as c')
            ->groupBy('tenant_id')
            ->pluck('c', 'tenant_id');

        $openComplaints = Complaint::query()
            ->whereIn('status', $this->openComplaintStatuses())
            ->selectRaw('tenant_id, count(*) as c')
            ->groupBy('tenant_id')
            ->pluck('c', 'tenant_id');

        $lastActivity = ActivityLog::query()
            ->selectRaw('tenant_id, max(created_at) as last_at')
            ->whereNotNull('tenant_id')
            ->groupBy('tenant_id')
            ->pluck('last_at', 'tenant_id');

        return response()->json([
            'tenants' => $tenants->map(fn (Tenant $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'slug' => $t->slug,
                'is_active' => $t->is_active,
                'orders_today' => (int) ($ordersToday[$t->id] ?? 0),
                'sla_breaches_today' => (int) ($slaToday[$t->id] ?? 0),
                'open_complaints' => (int) ($openComplaints[$t->id] ?? 0),
                'last_activity_at' => $lastActivity[$t->id] ?? null,
            ])->values(),
        ]);
    }

    /**
     * @return list<string|\BackedEnum>
     */
    protected function openComplaintStatuses(): array
    {
        if (enum_exists(ComplaintStatus::class)) {
            $open = [];
            foreach (ComplaintStatus::cases() as $case) {
                if (in_array($case->value, ['open', 'in_progress', 'assigned'], true)) {
                    $open[] = $case;
                }
            }

            return $open !== [] ? $open : ComplaintStatus::cases();
        }

        return ['open', 'in_progress'];
    }
}
