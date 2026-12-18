<?php

namespace App\Models;

use App\Enums\InventoryDeductionMode;
use App\Services\TenantUrlBuilder;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'slug',
        'contact_number',
        'other_contact_number',
        'email',
        'address_line_1',
        'address_line_2',
        'contact_person_name',
        'owner_name',
        'owner_cnic',
        'logo',
        'signed_agreement_path',
        'signed_agreement_uploaded_at',
        'is_active',
        'tax_rate_percent',
        'max_tables',
        'allow_negative_stock',
        'auto_disable_menu_items',
        'inventory_deduction_mode',
        'kitchen_sla_minutes',
        'restaurant_qr_token',
        'games_enabled',
        'show_table_label_in_games',
    ];

    /**
     * @var list<string>
     */
    protected $appends = [
        'full_address',
    ];

    protected static function booted(): void
    {
        static::creating(function (Tenant $tenant): void {
            if (! $tenant->restaurant_qr_token) {
                $tenant->restaurant_qr_token = (string) Str::uuid();
            }
        });

        static::created(function (Tenant $tenant): void {
            TenantPaymentMethod::seedDefaultsFor((string) $tenant->id);
        });
    }

    public function logoUrl(): ?string
    {
        return $this->logo ? url('storage/'.$this->logo) : null;
    }

    public function regenerateRestaurantQrToken(): string
    {
        $this->restaurant_qr_token = (string) Str::uuid();
        $this->save();

        return $this->restaurant_qr_token;
    }

    /**
     * Single-line address for APIs that historically exposed `location`.
     */
    protected function fullAddress(): Attribute
    {
        return Attribute::get(function (): string {
            return collect([$this->address_line_1, $this->address_line_2])
                ->filter(fn (?string $part): bool => is_string($part) && trim($part) !== '')
                ->map(fn (string $part): string => trim($part))
                ->implode(', ');
        });
    }

    public function signedAgreementUrl(): ?string
    {
        return $this->signed_agreement_path
            ? "/api/platform/tenants/{$this->id}/agreement/signed"
            : null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'tax_rate_percent' => 'decimal:2',
            'max_tables' => 'integer',
            'allow_negative_stock' => 'boolean',
            'auto_disable_menu_items' => 'boolean',
            'inventory_deduction_mode' => InventoryDeductionMode::class,
            'kitchen_sla_minutes' => 'integer',
            'signed_agreement_uploaded_at' => 'datetime',
            'games_enabled' => 'boolean',
            'show_table_label_in_games' => 'boolean',
        ];
    }

    public function inventoryItems(): HasMany
    {
        return $this->hasMany(InventoryItem::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(TenantSubscription::class);
    }

    public function features(): BelongsToMany
    {
        return $this->belongsToMany(Feature::class, 'tenant_feature');
    }

    public function hasFeature(string $featureSlug): bool
    {
        $slug = trim($featureSlug);
        if ($slug === '') {
            return false;
        }

        if ($this->relationLoaded('features')) {
            return $this->features
                ->contains(fn (Feature $feature): bool => $feature->is_active && $feature->slug === $slug);
        }

        return $this->features()
            ->where('features.slug', $slug)
            ->where('features.is_active', true)
            ->exists();
    }

    public function floors(): HasMany
    {
        return $this->hasMany(Floor::class);
    }

    public function diningTables(): HasMany
    {
        return $this->hasMany(DiningTable::class);
    }

    public function menuCategories(): HasMany
    {
        return $this->hasMany(MenuCategory::class);
    }

    public function paymentMethods(): HasMany
    {
        return $this->hasMany(TenantPaymentMethod::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function activeSubscription(): ?TenantSubscription
    {
        return $this->subscriptions()
            ->whereIn('status', ['active', 'past_due', 'trialing'])
            ->latest('starts_at')
            ->first();
    }

    public static function makeSlug(string $restaurantName): string
    {
        $slug = Str::slug($restaurantName);

        if ($slug === '') {
            $slug = 'restaurant';
        }

        $base = $slug;
        $counter = 1;

        while (static::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$counter;
            $counter++;
        }

        return $slug;
    }

    public function url(?string $scheme = null): string
    {
        return app(TenantUrlBuilder::class)->baseUrl($this, $scheme);
    }

    /**
     * Feature slugs exposed on auth/session payloads for UI gating.
     *
     * @return list<string>
     */
    public function authFeatureSlugs(): array
    {
        $features = $this->relationLoaded('features')
            ? $this->features
            : $this->features()->where('features.is_active', true)->get();

        return $features
            ->filter(fn (Feature $feature): bool => (bool) $feature->is_active)
            ->map(fn (Feature $feature): string => (string) $feature->slug)
            ->filter(fn (string $slug): bool => $slug !== '')
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function authPayload(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'email' => $this->email,
            'address_line_1' => $this->address_line_1,
            'address_line_2' => $this->address_line_2,
            'full_address' => $this->full_address,
            'location' => $this->full_address,
            'logo' => $this->logoUrl(),
            'is_active' => $this->is_active,
            'max_tables' => $this->max_tables,
            'feature_slugs' => $this->authFeatureSlugs(),
        ];
    }

    public function restaurantQrUrl(?string $scheme = null): string
    {
        return app(TenantUrlBuilder::class)->restaurantQrUrl($this, $scheme);
    }
}
