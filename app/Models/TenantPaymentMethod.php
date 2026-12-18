<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Models\Concerns\BelongsToTenant;
use App\Support\TaxRate;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class TenantPaymentMethod extends Model
{
    use BelongsToTenant, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'method',
        'label',
        'icon',
        'tax_rate_percent',
        'is_active',
        'sort_order',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'tax_rate_percent' => 'decimal:2',
        ];
    }

    /**
     * Label/icon for a stored method key (tenant-defined or legacy catalog).
     *
     * @return array{method: string, label: string, icon: string}
     */
    public static function describe(string $key, ?self $row = null): array
    {
        $catalog = PaymentMethod::tryFrom($key);
        if ($catalog === PaymentMethod::PayAtTable) {
            $key = PaymentMethod::Cash->value;
        }

        return [
            'method' => $key,
            'label' => $row?->label ?? $catalog?->label() ?? Str::headline($key),
            'icon' => $row?->icon ?? $catalog?->iconKey() ?? 'custom',
        ];
    }

    /**
     * Seed the catalog methods once for a tenant that has none yet.
     */
    public static function seedDefaultsFor(string $tenantId): void
    {
        if (static::query()->where('tenant_id', $tenantId)->exists()) {
            return;
        }

        $tax = TaxRate::for(Tenant::query()->find($tenantId));
        foreach (PaymentMethod::catalog() as $index => $method) {
            static::query()->firstOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'method' => $method->value,
                ],
                [
                    'label' => $method->label(),
                    'icon' => $method->iconKey(),
                    'tax_rate_percent' => $tax,
                    'is_active' => true,
                    'sort_order' => $index,
                ]
            );
        }
    }
}
