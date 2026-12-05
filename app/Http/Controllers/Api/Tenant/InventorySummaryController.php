<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Services\Inventory\StockService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;

class InventorySummaryController extends Controller
{
    public function __invoke(StockService $stock): JsonResponse
    {
        return response()->json([
            'summary' => $stock->summary(TenantContext::tenant()),
        ]);
    }
}
