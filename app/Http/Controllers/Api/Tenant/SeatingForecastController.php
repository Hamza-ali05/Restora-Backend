<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Services\SeatingEngine;
use App\Support\ManagerFloorScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SeatingForecastController extends Controller
{
    public function __construct(
        protected SeatingEngine $engine,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        return response()->json([
            'tables' => $this->engine->forecast(null, ManagerFloorScope::ids($request->user()) ?: null),
        ]);
    }
}
