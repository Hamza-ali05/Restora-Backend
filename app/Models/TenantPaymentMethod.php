<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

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
            'method' => PaymentMethod::class,
        ];
    }

    /**
     * Ensure the four catalog methods exist for a tenant.
     */
    public static function seedDefaultsFor(string $tenantId): void
    {
        foreach (PaymentMethod::catalog() as $index => $method) {
            static::query()->firstOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'method' => $method->value,
                ],
                [
                    'label' => $method->label(),
                    'icon' => $method->iconKey(),
                    'is_active' => true,
                    'sort_order' => $index,
                ]
            );
        }
    }
}
