<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Contracts\ActivityRecorder;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Models\TenantPaymentMethod;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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

    public function store(Request $request): JsonResponse
    {
        $tenantId = TenantContext::id();
        abort_unless($tenantId, 404);

        $data = $request->validate([
            'label' => ['required', 'string', 'min:2', 'max:80', 'regex:/^[\pL\pN][\pL\pN\s\/&\-]*$/u'],
            'tax_rate_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $key = Str::limit(Str::slug($data['label'], '_'), 32, '');
        $catalog = PaymentMethod::tryFrom($key);
        $icon = $catalog?->iconKey() ?? 'custom';
        if (TenantPaymentMethod::query()->where('method', $key)->exists() || $catalog === PaymentMethod::PayAtTable || $key === '') {
            throw ValidationException::withMessages([
                'label' => ['A payment method with this name already exists.'],
            ]);
        }

        $row = TenantPaymentMethod::query()->create([
            'tenant_id' => $tenantId,
            'method' => $key,
            'label' => $data['label'],
            'icon' => $icon,
            'tax_rate_percent' => $data['tax_rate_percent'],
            'is_active' => $data['is_active'] ?? true,
            'sort_order' => (int) TenantPaymentMethod::query()->max('sort_order') + 1,
        ]);

        $this->activity->record('payment_method.created', $row, [
            'method' => $row->method,
            'after' => ['label' => $row->label, 'tax_rate_percent' => (float) $row->tax_rate_percent],
        ]);

        return response()->json(['payment_method' => $this->payload($row)], 201);
    }

    public function update(Request $request, TenantPaymentMethod $paymentMethod): JsonResponse
    {
        $data = $request->validate([
            'is_active' => ['sometimes', 'boolean'],
            'label' => ['sometimes', 'string', 'min:2', 'max:80', 'regex:/^[\pL\pN][\pL\pN\s\/&\-]*$/u'],
            'tax_rate_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
        ]);

        $before = $paymentMethod->only(['is_active', 'label', 'tax_rate_percent']);
        $paymentMethod->fill($data)->save();

        $this->activity->record('payment_method.updated', $paymentMethod, [
            'method' => $paymentMethod->method,
            'before' => $before,
            'after' => $paymentMethod->only(['is_active', 'label', 'tax_rate_percent']),
        ]);

        return response()->json(['payment_method' => $this->payload($paymentMethod)]);
    }

    public function destroy(TenantPaymentMethod $paymentMethod): JsonResponse
    {
        $this->activity->record('payment_method.deleted', $paymentMethod, [
            'method' => $paymentMethod->method,
            'before' => ['label' => $paymentMethod->label],
        ]);
        $paymentMethod->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(TenantPaymentMethod $row): array
    {
        return [
            'id' => $row->id,
            'method' => $row->method,
            'label' => $row->label,
            'icon' => $row->icon,
            'tax_rate_percent' => (float) $row->tax_rate_percent,
            'is_active' => (bool) $row->is_active,
            'sort_order' => $row->sort_order,
        ];
    }
}
