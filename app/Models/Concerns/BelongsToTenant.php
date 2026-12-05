<?php

namespace App\Models\Concerns;

use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @mixin Model
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::creating(function (Model $model): void {
            // Respect an explicitly provided tenant_id, including null (platform users).
            if (array_key_exists('tenant_id', $model->getAttributes())) {
                return;
            }

            $tenant = TenantContext::tenant();

            if ($tenant) {
                $model->setAttribute('tenant_id', $tenant->id);
            }
        });

        static::addGlobalScope('tenant', function (Builder $builder): void {
            $tenant = TenantContext::tenant();

            if ($tenant) {
                $builder->where(
                    $builder->getModel()->getTable().'.tenant_id',
                    $tenant->id
                );
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
