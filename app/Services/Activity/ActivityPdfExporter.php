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
    /**
     * @param  Builder<ActivityLog>  $builder
     */
    public function download(
        Builder $builder,
        Carbon $from,
        Carbon $to,
        string $title,
        bool $showTenant = false,
    ): Response {
        $tenants = $showTenant
            ? Tenant::query()->get(['id', 'name', 'slug'])->keyBy('id')
            : collect();

        /** @var Collection<int, array<string, string>> $rows */
        $rows = collect();

        $builder->orderBy('created_at')->orderBy('id')->chunk(200, function ($chunk) use (&$rows, $tenants, $showTenant) {
            foreach ($chunk as $log) {
                /** @var ActivityLog $log */
                $tenantLabel = '—';
                if ($showTenant && $log->tenant_id) {
                    $tenant = $tenants->get($log->tenant_id);
                    $tenantLabel = $tenant?->name ?? (string) $log->tenant_id;
                }

                $actor = trim(($log->actor_name ?? '—').($log->actor_role ? ' · '.str_replace('_', ' ', (string) $log->actor_role) : ''));
                $event = trim(
                    str_replace(['.', '_'], [' ', ' '], (string) $log->action)
                    .($log->subject_label ? ' · '.$log->subject_label : '')
                );

                $rows->push([
                    'when' => optional($log->created_at)?->format('Y-m-d H:i') ?? '—',
                    'tenant' => $tenantLabel,
                    'event' => $event,
                    'actor' => $actor,
                    'severity' => (string) ($log->severity ?? 'info'),
                ]);
            }
        });

        $subtitle = 'From '.$from->toDateString().' to '.$to->toDateString().' · '.$rows->count().' events';
        $filename = Str::slug($title).'-'.$from->toDateString().'_'.$to->toDateString().'.pdf';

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
