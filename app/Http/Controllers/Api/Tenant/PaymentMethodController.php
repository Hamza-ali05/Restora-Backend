<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Contracts\ActivityRecorder;
use App\Http\Controllers\Controller;
use App\Models\TenantPaymentMethod;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentMethodController extends Controller
{
    public function __construct(
        protected ActivityRecorder $activity,
    ) {}

    public function index(): JsonResponse
    {
        $tenantId = TenantContext::id();
        abort_unless($tenantId, 404);
        TenantPaymentMethod::seedDefaultsFor($tenantId);

        $methods = TenantPaymentMethod::query()
            ->orderBy('sort_order')
            ->orderBy('label')
            ->get()
            ->map(fn (TenantPaymentMethod $row) => $this->payload($row));

        return response()->json(['payment_methods' => $methods]);
    }

    public function update(Request $request, TenantPaymentMethod $paymentMethod): JsonResponse
    {
        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $before = (bool) $paymentMethod->is_active;
        $paymentMethod->fill(['is_active' => $data['is_active']])->save();

        $this->activity->record('payment_method.updated', $paymentMethod, [
            'method' => $paymentMethod->method->value,
            'before' => ['is_active' => $before],
            'after' => ['is_active' => (bool) $paymentMethod->is_active],
        ]);

        return response()->json(['payment_method' => $this->payload($paymentMethod)]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(TenantPaymentMethod $row): array
    {
        return [
            'id' => $row->id,
            'method' => $row->method->value,
            'label' => $row->label,
            'icon' => $row->icon,
            'is_active' => (bool) $row->is_active,
            'sort_order' => $row->sort_order,
        ];
    }
}
