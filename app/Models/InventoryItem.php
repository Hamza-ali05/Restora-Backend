<?php

namespace App\Models;

use App\Enums\InventoryUnit;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\InventoryItemFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class InventoryItem extends Model
{
    /** @use HasFactory<InventoryItemFactory> */
    use BelongsToTenant, HasFactory, HasUuids, SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'name',
        'sku',
        'unit',
        'category',
        'current_quantity',
        'reorder_level',
        'cost_per_unit',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unit' => InventoryUnit::class,
            'current_quantity' => 'decimal:3',
            'reorder_level' => 'decimal:3',
            'cost_per_unit' => 'decimal:4',
            'is_active' => 'boolean',
        ];
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function recipeLines(): HasMany
    {
        return $this->hasMany(MenuItemIngredient::class);
    }

    public function isLowStock(): bool
    {
        return (float) $this->current_quantity <= (float) $this->reorder_level;
    }

    public function isOutOfStock(): bool
    {
        return (float) $this->current_quantity <= 0;
    }
}
