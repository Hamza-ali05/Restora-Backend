<?php

namespace App\Http\Controllers\Api\Public;

use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderPayload;
use App\Models\Order;
use App\Models\TableSession;
use App\Models\TenantPaymentMethod;
use App\Services\OrderWorkflow;
use App\Services\TableSessionService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function store(
        Request $request,
        OrderWorkflow $workflow,
        TableSessionService $sessions,
    ): JsonResponse {
        $tenantId = TenantContext::id();
        abort_unless($tenantId, 404);
        TenantPaymentMethod::seedDefaultsFor($tenantId);
        $allowedMethods = TenantPaymentMethod::query()
            ->where('is_active', true)
            ->pluck('method')
            ->map(fn ($m) => $m instanceof PaymentMethod ? $m->value : (string) $m)
            ->all();

        if ($allowedMethods === []) {
            throw ValidationException::withMessages([
                'payment_method' => ['No payment methods are available right now.'],
            ]);
        }

        $acceptedMethods = $allowedMethods;
        if (in_array(PaymentMethod::Cash->value, $allowedMethods, true)) {
            $acceptedMethods[] = PaymentMethod::PayAtTable->value;
        }

        $data = $request->validate([
            'guest_token' => ['required', 'uuid'],
            'guest_name' => ['nullable', 'string', 'max:120'],
            'guest_phone' => ['nullable', 'string', 'max:30'],
            'payment_method' => ['required', Rule::in($acceptedMethods)],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.menu_item_id' => ['nullable', 'uuid', 'required_without:items.*.menu_deal_id'],
            'items.*.menu_deal_id' => ['nullable', 'uuid', 'required_without:items.*.menu_item_id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:50'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
            'items.*.addon_ids' => ['nullable', 'array'],
            'items.*.addon_ids.*' => ['uuid'],
        ]);

        $session = TableSession::query()
            ->where('guest_token', $data['guest_token'])
            ->active()
            ->firstOrFail();

        $sessions->assertPartySizeConfirmed($session);

        $methodValue = $data['payment_method'] === PaymentMethod::PayAtTable->value
            ? PaymentMethod::Cash->value
            : $data['payment_method'];

        $order = $workflow->place(
            $session,
            $data['items'],
            PaymentMethod::from($methodValue),
            $data['notes'] ?? null,
            $data['guest_name'] ?? null,
            $data['guest_phone'] ?? null,
        );

        return response()->json([
            'order' => OrderPayload::make($order, public: true),
        ], 201);
    }

    public function show(Request $request, string $order): JsonResponse
    {
        $guestToken = $request->string('guest_token')->toString()
            ?: $request->header('X-Guest-Token');

        if (! is_string($guestToken) || $guestToken === '') {
            throw ValidationException::withMessages([
                'guest_token' => ['Guest token is required.'],
            ]);
        }

        $model = Order::query()
            ->whereKey($order)
            ->whereHas('tableSession', fn ($q) => $q->where('guest_token', $guestToken))
            ->firstOrFail();

        return response()->json([
            'order' => OrderPayload::make($model, public: true),
        ]);
    }
}
