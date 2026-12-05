<?php

namespace App\Http\Requests\Tenant;

use App\Enums\InventoryUnit;
use App\Models\InventoryItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateInventoryItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var InventoryItem|null $item */
        $item = $this->route('inventoryItem');

        return [
            'name' => ['sometimes', 'string', 'max:120'],
            'sku' => [
                'sometimes',
                'string',
                'max:64',
                Rule::unique('inventory_items', 'sku')
                    ->where(fn ($q) => $q->where('tenant_id', $this->user()?->tenant_id)->whereNull('deleted_at'))
                    ->ignore($item?->id),
            ],
            'unit' => ['sometimes', Rule::in(InventoryUnit::values())],
            'category' => ['sometimes', 'nullable', 'string', 'max:80'],
            'reorder_level' => ['sometimes', 'numeric', 'min:0'],
            'cost_per_unit' => ['sometimes', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
