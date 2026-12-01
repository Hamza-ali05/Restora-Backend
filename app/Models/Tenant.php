<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Tenant extends Model
{
    /** @use HasFactory<\Database\Factories\TenantFactory> */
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
    ];

    public function logoUrl(): ?string
    {
        return $this->logo ? url('storage/'.$this->logo) : null;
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
            'signed_agreement_uploaded_at' => 'datetime',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(TenantSubscription::class);
    }

    public function diningTables(): HasMany
    {
        return $this->hasMany(DiningTable::class);
    }

    public function menuCategories(): HasMany
    {
        return $this->hasMany(MenuCategory::class);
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
        $scheme ??= app()->environment('local') ? 'http' : 'https';
        $base = app()->environment('local')
            ? config('tenancy.local_tenant_base_domain')
            : config('tenancy.tenant_base_domain');

        $port = '';
        if (app()->environment('local')) {
            $frontendPort = env('FRONTEND_PORT', '5173');
            $port = ':'.$frontendPort;
        }

        return "{$scheme}://{$this->slug}.{$base}{$port}";
    }
}
