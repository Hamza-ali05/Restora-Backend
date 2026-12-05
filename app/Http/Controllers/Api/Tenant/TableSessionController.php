<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Enums\SessionCloseReason;
use App\Http\Controllers\Controller;
use App\Models\TableSession;
use App\Services\TableSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TableSessionController extends Controller
{
    public function __construct(
        protected TableSessionService $sessions,
    ) {}

    public function close(Request $request, TableSession $tableSession): JsonResponse
    {
        $data = $request->validate([
            'close_reason' => ['sometimes', Rule::in([
                SessionCloseReason::Paid->value,
                SessionCloseReason::Left->value,
                SessionCloseReason::ManagerClosed->value,
            ])],
        ]);

        $reason = SessionCloseReason::from(
            $data['close_reason'] ?? SessionCloseReason::ManagerClosed->value
        );

        $session = $this->sessions->close($tableSession, $reason, $request->user());

        return response()->json([
            'session' => [
                'id' => $session->id,
                'status' => $session->status?->value,
                'closed_at' => $session->closed_at,
                'close_reason' => $session->close_reason?->value,
                'dining_table_id' => $session->dining_table_id,
                'table_status' => $session->diningTable?->status?->value,
            ],
        ]);
    }
}
