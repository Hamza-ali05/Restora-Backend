<?php

namespace App\Services\Activity;

use App\Models\ActivityLog;
use App\Models\Tenant;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class ActivityPdfExporter
{
    /** Hard ceiling so an unfiltered export cannot exhaust memory. */
    private const MAX_ROWS = 5000;

    /**
     * @param  Builder<ActivityLog>  $builder
     */
    public function download(
        Builder $builder,
        ?Carbon $from,
        ?Carbon $to,
        string $title,
        bool $showTenant = false,
    ): Response {
        $tenants = $showTenant
            ? Tenant::query()->get(['id', 'name', 'slug'])->keyBy('id')
            : collect();

        /** @var Collection<int, array<string, string>> $rows */
        $rows = collect();

        $builder->orderByDesc('created_at')->orderByDesc('id')->chunk(200, function ($chunk) use (&$rows, $tenants, $showTenant) {
            foreach ($chunk as $log) {
                if ($rows->count() >= self::MAX_ROWS) {
                    return false;
                }

                /** @var ActivityLog $log */
                $tenantLabel = '—';
                if ($showTenant && $log->tenant_id) {
                    $tenant = $tenants->get($log->tenant_id);
                    $tenantLabel = $tenant?->name ?? (string) $log->tenant_id;
                }

                $actor = trim(($log->actor_name ?? '—').($log->actor_role ? ' · '.Str::headline((string) $log->actor_role) : ''));
                $event = trim(
                    Str::headline(str_replace('.', ' ', (string) $log->action))
                    .($log->subject_label ? ' · '.$log->subject_label : '')
                );

                $rows->push([
                    'when' => optional($log->created_at)?->format('Y-m-d H:i') ?? '—',
                    'tenant' => $tenantLabel,
                    'event' => $event,
                    'actor' => $actor,
                    'severity' => Str::headline((string) ($log->severity ?? 'info')),
                ]);
            }
        });

        $range = match (true) {
            $from && $to => 'From '.$from->toDateString().' to '.$to->toDateString(),
            (bool) $from => 'From '.$from->toDateString(),
            (bool) $to => 'Up to '.$to->toDateString(),
            default => 'All dates',
        };
        $subtitle = $range.' · '.$rows->count().' events';
        $filename = Str::slug($title).'-'.now()->format('Y-m-d_His').'.pdf';

        $pdf = Pdf::loadView('activity.export-pdf', [
            'title' => $title,
            'subtitle' => $subtitle,
            'rows' => $rows,
            'showTenant' => $showTenant,
        ])
            ->setPaper('a4', 'landscape')
            ->setOptions([
                'isRemoteEnabled' => false,
                'isHtml5ParserEnabled' => true,
                'defaultFont' => 'DejaVu Sans',
                'dpi' => 72,
            ]);

        return $pdf->download($filename);
    }
}
