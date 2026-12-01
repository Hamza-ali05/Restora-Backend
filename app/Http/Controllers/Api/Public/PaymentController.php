<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderPayload;
use App\Models\Order;
use App\Services\OrderWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PaymentController extends Controller
{
    public function __invoke(Request $request, string $order, OrderWorkflow $workflow): JsonResponse
    {
        $data = $request->validate([
            'guest_token' => ['required', 'uuid'],
        ]);

        $model = Order::query()
            ->whereKey($order)
            ->whereHas('tableSession', fn ($q) => $q->where('guest_token', $data['guest_token']))
            ->firstOrFail();

        if (! $model->payment) {
            throw ValidationException::withMessages([
                'order' => ['Payment record missing for this order.'],
            ]);
        }

        $workflow->markPaymentPaid($model);

        return response()->json([
            'order' => OrderPayload::make($model->fresh(['items', 'payment', 'events', 'diningTable']), public: true),
        ]);
    }
}
