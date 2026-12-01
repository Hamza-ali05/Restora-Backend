<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubscriptionPlanController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = SubscriptionPlan::query()->orderBy('price_monthly');

        if ($request->boolean('active_only')) {
            $query->where('is_active', true);
        }

        $plans = $query->get()->map(fn (SubscriptionPlan $plan) => $this->planPayload($plan));

        return response()->json(['plans' => $plans]);
    }

    public function update(Request $request, SubscriptionPlan $subscriptionPlan): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'price_monthly' => ['sometimes', 'numeric', 'min:0'],
            'price_yearly' => ['sometimes', 'numeric', 'min:0'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'features' => ['sometimes', 'array'],
            'features.*' => ['string', 'max:255'],
            'default_discount_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $subscriptionPlan->update($data);

        return response()->json([
            'plan' => $this->planPayload($subscriptionPlan->fresh()),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function planPayload(SubscriptionPlan $plan): array
    {
        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'slug' => $plan->slug,
            'price_monthly' => (float) $plan->price_monthly,
            'price_yearly' => (float) $plan->price_yearly,
            'currency' => $plan->currency,
            'features' => $plan->features ?? [],
            'default_discount_percent' => (float) $plan->default_discount_percent,
            'is_active' => (bool) $plan->is_active,
            'created_at' => $plan->created_at?->toIso8601String(),
            'updated_at' => $plan->updated_at?->toIso8601String(),
        ];
    }
}
