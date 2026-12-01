<?php

namespace App\Http\Controllers\Api\Platform;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class TenantController extends Controller
{
    /**
     * Require the signed-in platform admin password for sensitive restaurant actions.
     */
    protected function assertAdminPassword(Request $request): void
    {
        $request->validate([
            'admin_password' => ['required', 'string'],
        ]);

        $user = $request->user();

        if (! $user || ! Hash::check($request->input('admin_password'), $user->password)) {
            throw ValidationException::withMessages([
                'admin_password' => ['Platform admin password is incorrect.'],
            ]);
        }
    }

    public function index(): JsonResponse
    {
        $tenants = Tenant::query()
            ->withCount('users')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Tenant $tenant) => $this->tenantPayload($tenant));

        return response()->json(['tenants' => $tenants]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'restaurant_name' => ['required', 'string', 'max:255'],
            'address_line_1' => ['required', 'string', 'max:255'],
            'address_line_2' => ['nullable', 'string', 'max:255'],
            'contact_person_name' => ['required', 'string', 'max:255'],
            'owner_name' => ['required', 'string', 'max:255'],
            'owner_cnic' => ['nullable', 'string', 'regex:/^\d{5}-\d{7}-\d$/'],
            'contact_number' => ['required', 'string', 'max:30', 'regex:/^03\d{2}-?\d{7}$/'],
            'other_contact_number' => ['required', 'string', 'max:30', 'regex:/^03\d{2}-?\d{7}$/'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email', 'unique:tenants,email'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'logo' => ['nullable', 'file', 'mimes:png', 'max:2048'],
            'subscription_plan_id' => ['required', 'uuid', 'exists:subscription_plans,id'],
            'billing_period' => ['required', 'in:monthly,yearly'],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $plan = SubscriptionPlan::query()
            ->whereKey($data['subscription_plan_id'])
            ->where('is_active', true)
            ->first();

        if (! $plan) {
            throw ValidationException::withMessages([
                'subscription_plan_id' => ['Selected plan is unavailable.'],
            ]);
        }

        $billingPeriod = $data['billing_period'];
        $discountPercent = $this->normalizeDiscountPercent($data['discount_percent'] ?? null);
        $listPrice = $plan->priceForPeriod($billingPeriod);
        $chargeAmount = round($listPrice * (1 - ($discountPercent / 100)), 2);
        $periodEnd = $billingPeriod === 'yearly' ? now()->addYear() : now()->addMonth();

        $slug = Tenant::makeSlug($data['restaurant_name']);
        $logoPath = null;

        if ($request->hasFile('logo')) {
            $logoPath = $request->file('logo')->store('tenant-logos', 'public');
        }

        try {
            $result = DB::transaction(function () use (
                $data,
                $slug,
                $logoPath,
                $plan,
                $billingPeriod,
                $discountPercent,
                $chargeAmount,
                $periodEnd,
            ) {
                $ownerParts = preg_split('/\s+/', trim($data['owner_name']), 2) ?: [];
                $ownerFirst = $ownerParts[0] ?? $data['owner_name'];
                $ownerLast = $ownerParts[1] ?? 'Owner';

                $tenant = Tenant::query()->create([
                    'name' => $data['restaurant_name'],
                    'slug' => $slug,
                    'contact_number' => $data['contact_number'],
                    'other_contact_number' => $data['other_contact_number'],
                    'email' => $data['email'],
                    'address_line_1' => $data['address_line_1'],
                    'address_line_2' => $data['address_line_2'] ?? null,
                    'contact_person_name' => $data['contact_person_name'],
                    'owner_name' => $data['owner_name'],
                    'owner_cnic' => $data['owner_cnic'] ?? null,
                    'logo' => $logoPath,
                    'is_active' => true,
                ]);

                $owner = User::query()->create([
                    'tenant_id' => $tenant->id,
                    'first_name' => Str::limit($ownerFirst, 100, ''),
                    'last_name' => Str::limit($ownerLast, 100, ''),
                    'email' => $data['email'],
                    'mobile_number' => $data['contact_number'],
                    'password' => $data['password'],
                    'role' => UserRole::SuperAdmin,
                    'email_verified_at' => now(),
                ]);

                $subscription = TenantSubscription::query()->create([
                    'tenant_id' => $tenant->id,
                    'subscription_plan_id' => $plan->id,
                    'billing_period' => $billingPeriod,
                    'discount_percent' => $discountPercent,
                    'amount' => $chargeAmount,
                    'status' => SubscriptionStatus::Active,
                    'starts_at' => now(),
                    'ends_at' => $periodEnd,
                    'renews_at' => $periodEnd,
                ]);

                SubscriptionPayment::query()->create([
                    'tenant_id' => $tenant->id,
                    'tenant_subscription_id' => $subscription->id,
                    'amount' => $chargeAmount,
                    'currency' => $plan->currency,
                    'period_start' => now()->toDateString(),
                    'period_end' => $periodEnd->toDateString(),
                    'paid_at' => now(),
                    'due_at' => $periodEnd,
                    'status' => PaymentStatus::Paid,
                    'note' => 'Initial subscription payment',
                ]);

                return compact('tenant', 'owner');
            });
        } catch (\Throwable $e) {
            if ($logoPath) {
                Storage::disk('public')->delete($logoPath);
            }

            throw $e;
        }

        /** @var Tenant $tenant */
        $tenant = $result['tenant'];

        return response()->json([
            'tenant' => $this->tenantPayload($tenant->loadCount('users')),
            'owner' => [
                'id' => $result['owner']->id,
                'first_name' => $result['owner']->first_name,
                'last_name' => $result['owner']->last_name,
                'email' => $result['owner']->email,
                'role' => $result['owner']->role->value,
            ],
            'url' => $tenant->url(),
        ], 201);
    }

    public function show(Tenant $tenant): JsonResponse
    {
        return response()->json([
            'tenant' => $this->tenantPayload($tenant->loadCount('users')),
        ]);
    }

    public function update(Request $request, Tenant $tenant): JsonResponse
    {
        $this->assertAdminPassword($request);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'restaurant_name' => ['sometimes', 'string', 'max:255'],
            'address_line_1' => ['sometimes', 'required', 'string', 'max:255'],
            'address_line_2' => ['sometimes', 'nullable', 'string', 'max:255'],
            'contact_person_name' => ['sometimes', 'required', 'string', 'max:255'],
            'owner_name' => ['sometimes', 'required', 'string', 'max:255'],
            'owner_cnic' => ['sometimes', 'nullable', 'string', 'regex:/^\d{5}-\d{7}-\d$/'],
            'contact_number' => ['sometimes', 'string', 'max:30', 'regex:/^03\d{2}-?\d{7}$/'],
            'other_contact_number' => ['sometimes', 'string', 'max:30', 'regex:/^03\d{2}-?\d{7}$/'],
            'email' => ['sometimes', 'email', 'max:255', 'unique:tenants,email,'.$tenant->id],
            'is_active' => ['sometimes', 'boolean'],
            'logo' => ['nullable', 'file', 'mimes:png', 'max:2048'],
            'subscription_plan_id' => ['sometimes', 'uuid', 'exists:subscription_plans,id'],
            'billing_period' => ['sometimes', 'in:monthly,yearly'],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'admin_password' => ['required', 'string'],
        ]);

        unset($data['admin_password']);

        $planId = $data['subscription_plan_id'] ?? null;
        $billingPeriod = $data['billing_period'] ?? null;
        $discountInput = array_key_exists('discount_percent', $data) ? $data['discount_percent'] : null;
        unset($data['subscription_plan_id'], $data['billing_period'], $data['discount_percent']);

        if (isset($data['restaurant_name'])) {
            $data['name'] = $data['restaurant_name'];
            unset($data['restaurant_name']);
        }

        if (isset($data['name']) && $data['name'] !== $tenant->name) {
            $data['slug'] = Tenant::makeSlug($data['name']);
        }

        if ($request->hasFile('logo')) {
            if ($tenant->logo) {
                Storage::disk('public')->delete($tenant->logo);
            }

            $data['logo'] = $request->file('logo')->store('tenant-logos', 'public');
        }

        DB::transaction(function () use ($tenant, $data, $planId, $billingPeriod, $discountInput) {
            if ($data !== []) {
                $tenant->update($data);
            }

            if ($planId || $billingPeriod !== null || $discountInput !== null) {
                $this->syncTenantSubscription(
                    $tenant->fresh(),
                    $planId,
                    $billingPeriod,
                    $discountInput,
                );
            }
        });

        return response()->json([
            'tenant' => $this->tenantPayload($tenant->fresh()->loadCount('users')),
        ]);
    }

    public function activate(Request $request, Tenant $tenant): JsonResponse
    {
        $this->assertAdminPassword($request);

        $tenant->update(['is_active' => true]);

        return response()->json([
            'message' => 'Restaurant activated.',
            'tenant' => $this->tenantPayload($tenant->fresh()->loadCount('users')),
        ]);
    }

    public function deactivate(Request $request, Tenant $tenant): JsonResponse
    {
        $this->assertAdminPassword($request);

        $tenant->update(['is_active' => false]);

        return response()->json([
            'message' => 'Restaurant deactivated.',
            'tenant' => $this->tenantPayload($tenant->fresh()->loadCount('users')),
        ]);
    }

    public function destroy(Request $request, Tenant $tenant): JsonResponse
    {
        $this->assertAdminPassword($request);

        DB::transaction(function () use ($tenant) {
            if ($tenant->logo) {
                Storage::disk('public')->delete($tenant->logo);
            }

            User::query()->where('tenant_id', $tenant->id)->delete();
            $tenant->delete();
        });

        return response()->json([
            'message' => 'Restaurant deleted.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function tenantPayload(Tenant $tenant): array
    {
        $subscription = $tenant->activeSubscription();
        $plan = $subscription?->plan;

        return [
            'id' => $tenant->id,
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'contact_number' => $tenant->contact_number,
            'other_contact_number' => $tenant->other_contact_number,
            'email' => $tenant->email,
            'address_line_1' => $tenant->address_line_1,
            'address_line_2' => $tenant->address_line_2,
            'contact_person_name' => $tenant->contact_person_name,
            'owner_name' => $tenant->owner_name,
            'owner_cnic' => $tenant->owner_cnic,
            'location' => $tenant->address_line_1,
            'logo' => $tenant->logoUrl(),
            'is_active' => $tenant->is_active,
            'users_count' => $tenant->users_count ?? $tenant->users()->count(),
            'url' => $tenant->url(),
            'has_signed_agreement' => (bool) $tenant->signed_agreement_path,
            'signed_agreement_url' => $tenant->signedAgreementUrl(),
            'signed_agreement_uploaded_at' => $tenant->signed_agreement_uploaded_at?->toIso8601String(),
            'subscription' => $subscription ? [
                'id' => $subscription->id,
                'subscription_plan_id' => $subscription->subscription_plan_id,
                'billing_period' => $subscription->billing_period,
                'discount_percent' => (float) $subscription->discount_percent,
                'amount' => (float) $subscription->amount,
                'status' => $subscription->status->value,
                'starts_at' => $subscription->starts_at?->toIso8601String(),
                'ends_at' => $subscription->ends_at?->toIso8601String(),
                'renews_at' => $subscription->renews_at?->toIso8601String(),
                'plan' => $plan ? [
                    'id' => $plan->id,
                    'name' => $plan->name,
                    'slug' => $plan->slug,
                    'price_monthly' => (float) $plan->price_monthly,
                    'price_yearly' => (float) $plan->price_yearly,
                    'currency' => $plan->currency,
                    'features' => $plan->features ?? [],
                ] : null,
            ] : null,
            'created_at' => $tenant->created_at,
            'updated_at' => $tenant->updated_at,
        ];
    }

    protected function syncTenantSubscription(
        Tenant $tenant,
        ?string $planId,
        ?string $billingPeriod,
        mixed $discountInput,
    ): void {
        $subscription = $tenant->activeSubscription();

        $plan = SubscriptionPlan::query()
            ->whereKey($planId ?? $subscription?->subscription_plan_id)
            ->where('is_active', true)
            ->first();

        if (! $plan) {
            throw ValidationException::withMessages([
                'subscription_plan_id' => ['Selected plan is unavailable.'],
            ]);
        }

        $period = $billingPeriod
            ?? $subscription?->billing_period
            ?? 'monthly';

        // Empty/null discount clears it; otherwise keep the provided value.
        // Discounted amount is stored and reused every billing cycle until removed.
        $discountPercent = $discountInput !== null
            ? $this->normalizeDiscountPercent($discountInput)
            : (float) ($subscription?->discount_percent ?? 0);
        $listPrice = $plan->priceForPeriod($period);
        $chargeAmount = round($listPrice * (1 - ($discountPercent / 100)), 2);
        $periodEnd = $period === 'yearly' ? now()->addYear() : now()->addMonth();

        if ($subscription) {
            $subscription->update([
                'subscription_plan_id' => $plan->id,
                'billing_period' => $period,
                'discount_percent' => $discountPercent,
                'amount' => $chargeAmount,
                'ends_at' => $periodEnd,
                'renews_at' => $periodEnd,
            ]);

            return;
        }

        TenantSubscription::query()->create([
            'tenant_id' => $tenant->id,
            'subscription_plan_id' => $plan->id,
            'billing_period' => $period,
            'discount_percent' => $discountPercent,
            'amount' => $chargeAmount,
            'status' => SubscriptionStatus::Active,
            'starts_at' => now(),
            'ends_at' => $periodEnd,
            'renews_at' => $periodEnd,
        ]);
    }

    protected function normalizeDiscountPercent(mixed $value): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }

        return max(0.0, min(100.0, (float) $value));
    }
}
