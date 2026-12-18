<?php

namespace App\Http\Controllers\Api\Platform;

use App\Contracts\ActivityRecorder;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Feature;
use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Support\InputRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class TenantController extends Controller
{
    public function __construct(
        protected ActivityRecorder $activity,
    ) {}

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
            ->withCount(['users', 'diningTables'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Tenant $tenant) => $this->tenantPayload($tenant));

        return response()->json(['tenants' => $tenants]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'restaurant_name' => ['required', ...InputRules::name()],
            'address_line_1' => ['required', 'string', 'max:255'],
            'address_line_2' => ['nullable', 'string', 'max:255'],
            'contact_person_name' => ['required', ...InputRules::name()],
            'owner_name' => ['required', ...InputRules::name()],
            'owner_cnic' => ['nullable', 'string', 'regex:/^\d{5}-\d{7}-\d$/'],
            'max_tables' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'contact_number' => ['required', 'string', 'max:30', 'regex:/^03\d{2}-?\d{7}$/'],
            'other_contact_number' => ['required', 'string', 'max:30', 'regex:/^03\d{2}-?\d{7}$/'],
            'email' => ['required', ...InputRules::email(), 'unique:users,email', 'unique:tenants,email'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'logo' => ['nullable', ...InputRules::image()],
            'feature_ids' => ['required', 'array', 'min:1'],
            'feature_ids.*' => [
                'uuid',
                Rule::exists('features', 'id')->where(fn ($query) => $query->where('is_active', true)),
            ],
            'billing_period' => ['required', 'in:monthly,yearly'],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ], self::fieldMessages());

        $features = $this->resolveActiveFeatures($data['feature_ids']);

        $billingPeriod = $data['billing_period'];
        $discountPercent = $this->normalizeDiscountPercent($data['discount_percent'] ?? null);
        $listPrice = $this->listPriceForFeatures($features, $billingPeriod);
        $chargeAmount = round($listPrice * (1 - ($discountPercent / 100)), 2);
        $periodEnd = $billingPeriod === 'yearly' ? now()->addYear() : now()->addMonth();
        $currency = $features->first()?->currency ?? 'PKR';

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
                $features,
                $billingPeriod,
                $discountPercent,
                $chargeAmount,
                $periodEnd,
                $currency,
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
                    'max_tables' => $data['max_tables'] ?? null,
                    'logo' => $logoPath,
                    'is_active' => true,
                    'restaurant_qr_token' => (string) Str::uuid(),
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

                $tenant->features()->sync($features->pluck('id')->all());

                $subscription = TenantSubscription::query()->create([
                    'tenant_id' => $tenant->id,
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
                    'currency' => $currency,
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

        $this->activity->record('tenant.created', $tenant, [
            'tenant_id' => $tenant->id,
            'broadcast' => false,
            'slug' => $tenant->slug,
            'name' => $tenant->name,
        ]);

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
            'name' => ['sometimes', ...InputRules::name()],
            'restaurant_name' => ['sometimes', ...InputRules::name()],
            'address_line_1' => ['sometimes', 'required', 'string', 'max:255'],
            'address_line_2' => ['sometimes', 'nullable', 'string', 'max:255'],
            'contact_person_name' => ['sometimes', 'required', ...InputRules::name()],
            'owner_name' => ['sometimes', 'required', ...InputRules::name()],
            'owner_cnic' => ['sometimes', 'nullable', 'string', 'regex:/^\d{5}-\d{7}-\d$/'],
            'max_tables' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            'contact_number' => ['sometimes', 'string', 'max:30', 'regex:/^03\d{2}-?\d{7}$/'],
            'other_contact_number' => ['sometimes', 'string', 'max:30', 'regex:/^03\d{2}-?\d{7}$/'],
            'email' => ['sometimes', ...InputRules::email(), 'unique:tenants,email,'.$tenant->id],
            'is_active' => ['sometimes', 'boolean'],
            'logo' => ['nullable', ...InputRules::image()],
            'feature_ids' => ['sometimes', 'array', 'min:1'],
            'feature_ids.*' => [
                'uuid',
                Rule::exists('features', 'id')->where(fn ($query) => $query->where('is_active', true)),
            ],
            'billing_period' => ['sometimes', 'in:monthly,yearly'],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'admin_password' => ['required', 'string'],
        ], self::fieldMessages());

        unset($data['admin_password']);

        $featureIds = $data['feature_ids'] ?? null;
        $billingPeriod = $data['billing_period'] ?? null;
        $discountInput = array_key_exists('discount_percent', $data) ? $data['discount_percent'] : null;
        unset($data['feature_ids'], $data['billing_period'], $data['discount_percent']);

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

        $before = $tenant->only([
            'name', 'slug', 'email', 'contact_number', 'other_contact_number',
            'address_line_1', 'address_line_2', 'contact_person_name', 'owner_name', 'owner_cnic', 'max_tables', 'is_active',
        ]);

        DB::transaction(function () use ($tenant, $data, $featureIds, $billingPeriod, $discountInput) {
            if ($data !== []) {
                $tenant->update($data);
            }

            $tenant = $tenant->fresh();

            if ($featureIds !== null) {
                $features = $this->resolveActiveFeatures($featureIds);
                $tenant->features()->sync($features->pluck('id')->all());
                $tenant->load('features');
            }

            if ($featureIds !== null || $billingPeriod !== null || $discountInput !== null) {
                $this->syncTenantBilling($tenant, $billingPeriod, $discountInput);
            }
        });

        $fresh = $tenant->fresh();
        $this->activity->record('tenant.updated', $fresh, [
            'tenant_id' => $fresh->id,
            'broadcast' => false,
            'before' => $before,
            'after' => $fresh->only([
                'name', 'slug', 'email', 'contact_number', 'other_contact_number',
                'address_line_1', 'address_line_2', 'contact_person_name', 'owner_name', 'owner_cnic', 'max_tables', 'is_active',
            ]),
            'subscription_changed' => $featureIds !== null || $billingPeriod !== null || $discountInput !== null,
        ]);

        return response()->json([
            'tenant' => $this->tenantPayload($fresh->loadCount('users')),
        ]);
    }

    public function activate(Request $request, Tenant $tenant): JsonResponse
    {
        $this->assertAdminPassword($request);

        $tenant->update(['is_active' => true]);

        $fresh = $tenant->fresh();
        $this->activity->record('tenant.activated', $fresh, [
            'tenant_id' => $fresh->id,
            'broadcast' => false,
        ]);

        return response()->json([
            'message' => 'Restaurant activated.',
            'tenant' => $this->tenantPayload($fresh->loadCount('users')),
        ]);
    }

    public function deactivate(Request $request, Tenant $tenant): JsonResponse
    {
        $this->assertAdminPassword($request);

        $tenant->update(['is_active' => false]);

        $fresh = $tenant->fresh();
        $this->activity->record('tenant.deactivated', $fresh, [
            'tenant_id' => $fresh->id,
            'broadcast' => false,
        ]);

        return response()->json([
            'message' => 'Restaurant deactivated.',
            'tenant' => $this->tenantPayload($fresh->loadCount('users')),
        ]);
    }

    public function destroy(Request $request, Tenant $tenant): JsonResponse
    {
        $this->assertAdminPassword($request);

        $snapshot = $tenant->only(['id', 'name', 'slug', 'email', 'is_active']);

        DB::transaction(function () use ($tenant) {
            if ($tenant->logo) {
                Storage::disk('public')->delete($tenant->logo);
            }

            User::query()->where('tenant_id', $tenant->id)->delete();
            $tenant->delete();
        });

        $this->activity->record('tenant.deleted', null, [
            'tenant_id' => $snapshot['id'],
            'broadcast' => false,
            'subject_type' => Tenant::class,
            'subject_id' => $snapshot['id'],
            'subject_label' => $snapshot['name'] ?? null,
            'properties' => ['deleted' => $snapshot],
        ]);

        return response()->json([
            'message' => 'Restaurant deleted.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    /** @return array<string, string> */
    protected static function fieldMessages(): array
    {
        return [
            'restaurant_name.regex' => InputRules::NAME_MESSAGE,
            'name.regex' => InputRules::NAME_MESSAGE,
            'contact_person_name.regex' => InputRules::NAME_MESSAGE,
            'owner_name.regex' => InputRules::NAME_MESSAGE,
            'email.regex' => InputRules::EMAIL_MESSAGE,
            'logo.max' => 'The logo may not be larger than 250 KB.',
        ];
    }

    protected function tenantPayload(Tenant $tenant): array
    {
        $tenant->loadMissing('features');
        $subscription = $tenant->activeSubscription();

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
            'max_tables' => $tenant->max_tables,
            'full_address' => $tenant->full_address,
            'location' => $tenant->full_address,
            'logo' => $tenant->logoUrl(),
            'is_active' => $tenant->is_active,
            'users_count' => $tenant->users_count ?? $tenant->users()->count(),
            'tables_count' => $tenant->dining_tables_count ?? $tenant->diningTables()->count(),
            'url' => $tenant->url(),
            'has_signed_agreement' => (bool) $tenant->signed_agreement_path,
            'signed_agreement_url' => $tenant->signedAgreementUrl(),
            'signed_agreement_uploaded_at' => $tenant->signed_agreement_uploaded_at?->toIso8601String(),
            'features' => $tenant->features->map(fn (Feature $feature) => $feature->apiPayload())->values()->all(),
            'subscription' => $subscription ? [
                'id' => $subscription->id,
                'billing_period' => $subscription->billing_period,
                'discount_percent' => (float) $subscription->discount_percent,
                'amount' => (float) $subscription->amount,
                'status' => $subscription->status->value,
                'starts_at' => $subscription->starts_at?->toIso8601String(),
                'ends_at' => $subscription->ends_at?->toIso8601String(),
                'renews_at' => $subscription->renews_at?->toIso8601String(),
            ] : null,
            'created_at' => $tenant->created_at,
            'updated_at' => $tenant->updated_at,
        ];
    }

    /**
     * @param  list<string>  $featureIds
     * @return \Illuminate\Support\Collection<int, Feature>
     */
    protected function resolveActiveFeatures(array $featureIds): \Illuminate\Support\Collection
    {
        $uniqueIds = array_values(array_unique($featureIds));

        $features = Feature::query()
            ->whereIn('id', $uniqueIds)
            ->where('is_active', true)
            ->get();

        if ($features->count() !== count($uniqueIds)) {
            throw ValidationException::withMessages([
                'feature_ids' => ['One or more selected features are unavailable.'],
            ]);
        }

        return $features;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Feature>  $features
     */
    protected function listPriceForFeatures(\Illuminate\Support\Collection $features, string $billingPeriod): float
    {
        return $features->sum(fn (Feature $feature): float => $feature->priceForPeriod($billingPeriod));
    }

    protected function syncTenantBilling(
        Tenant $tenant,
        ?string $billingPeriod,
        mixed $discountInput,
    ): void {
        $tenant->loadMissing('features');

        if ($tenant->features->isEmpty()) {
            throw ValidationException::withMessages([
                'feature_ids' => ['At least one active feature must be assigned to calculate billing.'],
            ]);
        }

        $subscription = $tenant->activeSubscription();

        $period = $billingPeriod
            ?? $subscription?->billing_period
            ?? 'monthly';

        $discountPercent = $discountInput !== null
            ? $this->normalizeDiscountPercent($discountInput)
            : (float) ($subscription?->discount_percent ?? 0);
        $listPrice = $this->listPriceForFeatures($tenant->features, $period);
        $chargeAmount = round($listPrice * (1 - ($discountPercent / 100)), 2);
        $periodEnd = $period === 'yearly' ? now()->addYear() : now()->addMonth();

        if ($subscription) {
            $subscription->update([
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
