<?php

namespace App\Services;

use App\Models\DiningTable;
use App\Models\Tenant;
use App\Support\TenantContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class QrPdfService
{
    public function __construct(
        protected QrCodeService $qrCodes,
        protected TenantUrlBuilder $urls,
    ) {}

    public function tableCardPdf(DiningTable $table): Response
    {
        $table->loadMissing(['floor', 'tenant']);
        $card = $this->cardData($table, $this->logoDataUri($table->tenant), 220);

        $pdf = Pdf::loadView('qr.table-card', ['card' => $card])
            ->setPaper('a6')
            ->setOptions($this->pdfOptions());

        $filename = Str::slug(($table->tenant?->slug ?? 'tenant').'-'.($table->floor?->name ?? 'floor').'-'.$table->label).'.pdf';

        return $pdf->download($filename);
    }

    /**
     * @param  Collection<int, DiningTable>  $tables
     */
    public function tablesBatchPdf(Collection $tables, string $layout = 'grid'): Response
    {
        $tenant = TenantContext::tenant();
        abort_unless($tenant, 404);

        $logo = $this->logoDataUri($tenant);
        $qrSize = $layout === 'single' ? 200 : 120;
        $cards = $tables->map(fn (DiningTable $table) => $this->cardData($table, $logo, $qrSize))->values();

        if ($layout === 'single') {
            $pdf = Pdf::loadView('qr.tables-single', ['cards' => $cards])
                ->setPaper('a6')
                ->setOptions($this->pdfOptions());
        } else {
            $pages = $cards->chunk(6)->values();
            $pdf = Pdf::loadView('qr.tables-grid', ['pages' => $pages])
                ->setPaper('a4')
                ->setOptions($this->pdfOptions());
        }

        $floorName = 'tables';
        $floorIds = $tables->pluck('floor_id')->unique()->filter();
        if ($floorIds->count() === 1) {
            $floorName = $tables->first()?->floor?->name ?? 'tables';
        }

        $filename = Str::slug($tenant->slug.'-'.$floorName.'-tables').'.pdf';

        return $pdf->download($filename);
    }

    public function restaurantPosterPdf(Tenant $tenant): Response
    {
        $qr = $this->qrCodes->forRestaurant($tenant);

        $pdf = Pdf::loadView('qr.restaurant-poster', [
            'tenant' => $tenant,
            'logoUrl' => $this->logoDataUri($tenant),
            'qrSvg' => $qr['svg'],
            'qrDataUri' => $qr['data_uri'],
            'scanUrl' => $qr['payload'],
        ])
            ->setPaper('a4')
            ->setOptions($this->pdfOptions());

        $filename = Str::slug($tenant->slug.'-restaurant-qr').'.pdf';

        return $pdf->download($filename);
    }

    /**
     * @return array<string, mixed>
     */
    protected function cardData(DiningTable $table, ?string $logoDataUri = null, int $qrSize = 160): array
    {
        $qr = $this->qrCodes->forTable($table, $qrSize);

        return [
            'restaurant_name' => $table->tenant?->name ?? 'Restaurant',
            'logo_data_uri' => $logoDataUri ?? $this->logoDataUri($table->tenant),
            'floor_name' => $table->floor?->name ?? 'Floor',
            'label' => $table->label,
            'capacity' => $table->capacity,
            'qr_svg' => $qr['svg'],
            'qr_data_uri' => $qr['data_uri'],
            'scan_url' => $qr['payload'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function pdfOptions(): array
    {
        return [
            'isRemoteEnabled' => false,
            'isHtml5ParserEnabled' => true,
            'isFontSubsettingEnabled' => false,
            'defaultFont' => 'DejaVu Sans',
            'dpi' => 72,
        ];
    }

    protected function logoDataUri(?Tenant $tenant): ?string
    {
        if (! $tenant?->logo) {
            return null;
        }

        $path = storage_path('app/public/'.$tenant->logo);
        if (! is_file($path)) {
            return null;
        }

        $mime = mime_content_type($path) ?: 'image/png';
        $binary = file_get_contents($path);
        if ($binary === false) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode($binary);
    }
}
