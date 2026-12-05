<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MenuItem extends Model
{
    use BelongsToTenant, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'menu_category_id',
        'name',
        'description',
        'price',
        'discount_percent',
        'currency',
        'image_path',
        'prep_minutes',
        'is_available',
        'is_specialty',
        'is_starred',
        'sort_order',
    ];

    public const MAX_STARRED = 3;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'discount_percent' => 'decimal:2',
            'prep_minutes' => 'integer',
            'is_available' => 'boolean',
            'is_specialty' => 'boolean',
            'is_starred' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function effectivePrice(): float
    {
        $price = (float) $this->price;
        $discount = (float) ($this->discount_percent ?? 0);

        if ($discount <= 0) {
            return round($price, 2);
        }

        $discount = min(100, max(0, $discount));

        return round($price * (1 - ($discount / 100)), 2);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(MenuCategory::class, 'menu_category_id');
    }

    public function ingredients(): HasMany
    {
        return $this->hasMany(MenuItemIngredient::class);
    }

    public function addons(): BelongsToMany
    {
        return $this->belongsToMany(MenuAddon::class, 'menu_item_addon');
    }

    public function imageUrl(): ?string
    {
        return $this->image_path ? url('storage/'.$this->image_path) : null;
    }
}
