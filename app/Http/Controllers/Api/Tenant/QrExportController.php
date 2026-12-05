<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Contracts\ActivityRecorder;
use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Services\QrCodeService;
use App\Services\QrPdfService;
use App\Services\TenantUrlBuilder;
use App\Support\ManagerFloorScope;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class QrExportController extends Controller
{
    public function __construct(
        protected QrCodeService $qrCodes,
        protected QrPdfService $pdfs,
        protected TenantUrlBuilder $urls,
        protected ActivityRecorder $activity,
    ) {}

    public function tableSvg(DiningTable $diningTable): Response
    {
        ManagerFloorScope::assertTableAccessible($diningTable, request()->user());

        $result = $this->qrCodes->forTable($diningTable);

        $this->activity->record('table.qr_downloaded', $diningTable, [
            'format' => 'svg',
            'kind' => 'table',
        ]);

        return response($result['svg'], 200, [
            'Content-Type' => 'image/svg+xml',
            'Content-Disposition' => 'inline; filename="'.$diningTable->label.'.svg"',
        ]);
    }

    public function tablePdf(DiningTable $diningTable): SymfonyResponse
    {
        ManagerFloorScope::assertTableAccessible($diningTable, request()->user());

        $response = $this->pdfs->tableCardPdf($diningTable);

        $this->activity->record('table.qr_downloaded', $diningTable, [
            'format' => 'pdf',
            'kind' => 'table',
        ]);

        return $response;
    }

    public function tablesPdf(Request $request): SymfonyResponse
    {
        $data = $request->validate([
            'floor_id' => ['sometimes', 'nullable', 'uuid'],
            'table_ids' => ['sometimes', 'array'],
            'table_ids.*' => ['uuid'],
            'layout' => ['sometimes', 'in:single,grid'],
        ]);

        $query = DiningTable::query()
            ->with(['floor', 'tenant'])
            ->orderBy('label');

        ManagerFloorScope::constrainDiningTables($query, $request->user());

        if (! empty($data['floor_id'])) {
            ManagerFloorScope::assertFloorIdAllowed($data['floor_id'], $request->user());
            $query->where('floor_id', $data['floor_id']);
        }

        if (! empty($data['table_ids'])) {
            $query->whereIn('id', $data['table_ids']);
        }

        $tables = $query->get();
        $layout = $data['layout'] ?? 'grid';

        $response = $this->pdfs->tablesBatchPdf($tables, $layout);

        $this->activity->record('table.qr_downloaded', TenantContext::tenant(), [
            'format' => 'pdf',
            'kind' => 'tables_batch',
            'layout' => $layout,
            'count' => $tables->count(),
            'floor_id' => $data['floor_id'] ?? null,
        ]);

        return $response;
    }

    public function restaurantMeta(): JsonResponse
    {
        $tenant = TenantContext::tenant();
        abort_unless($tenant, 404);

        return response()->json([
            'restaurant_qr_token' => $tenant->restaurant_qr_token,
            'restaurant_qr_url' => $tenant->restaurant_qr_token
                ? $this->urls->restaurantQrUrl($tenant)
                : null,
        ]);
    }

    public function restaurantSvg(): Response
    {
        $tenant = TenantContext::tenant();
        abort_unless($tenant, 404);
        abort_unless($tenant->restaurant_qr_token, 404);

        $result = $this->qrCodes->forRestaurant($tenant);

        $this->activity->record('restaurant.qr_downloaded', $tenant, [
            'format' => 'svg',
            'kind' => 'restaurant',
        ]);

        return response($result['svg'], 200, [
            'Content-Type' => 'image/svg+xml',
            'Content-Disposition' => 'inline; filename="'.$tenant->slug.'-restaurant.svg"',
        ]);
    }

    public function restaurantPdf(): SymfonyResponse
    {
        $tenant = TenantContext::tenant();
        abort_unless($tenant, 404);

        $response = $this->pdfs->restaurantPosterPdf($tenant);

        $this->activity->record('restaurant.qr_downloaded', $tenant, [
            'format' => 'pdf',
            'kind' => 'restaurant',
        ]);

        return $response;
    }

    public function regenerateRestaurant(): JsonResponse
    {
        $tenant = TenantContext::tenant();
        abort_unless($tenant, 404);

        $tenant->regenerateRestaurantQrToken();

        $this->activity->record('restaurant.qr_regenerated', $tenant, [
            'format' => 'token',
            'kind' => 'restaurant_regenerate',
        ]);

        return response()->json([
            'restaurant_qr_token' => $tenant->restaurant_qr_token,
            'restaurant_qr_url' => $this->urls->restaurantQrUrl($tenant),
        ]);
    }
}
