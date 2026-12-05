<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Services\Inventory\OrderInventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class InventoryUsageReportController extends Controller
{
    public function __invoke(Request $request, OrderInventoryService $inventory): JsonResponse
    {
        $data = $request->validate([
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'group' => ['sometimes', Rule::in(['item', 'day'])],
        ]);

        $from = isset($data['from']) ? Carbon::parse($data['from']) : null;
        $to = isset($data['to']) ? Carbon::parse($data['to']) : null;
        $group = $data['group'] ?? 'item';

        return response()->json([
            'group' => $group,
            'rows' => $inventory->usageReport($from, $to, $group),
        ]);
    }
}
