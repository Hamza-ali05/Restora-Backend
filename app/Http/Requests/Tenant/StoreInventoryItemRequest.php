<?php

namespace App\Http\Requests\Tenant;

use App\Enums\InventoryUnit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreInventoryItemRequest extends FormRequest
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
        return [
            'name' => ['required', 'string', 'max:120'],
            'sku' => [
                'required',
                'string',
                'max:64',
                Rule::unique('inventory_items', 'sku')->where(
                    fn ($q) => $q->where('tenant_id', $this->user()?->tenant_id)->whereNull('deleted_at')
                ),
            ],
            'unit' => ['required', Rule::in(InventoryUnit::values())],
            'category' => ['sometimes', 'nullable', 'string', 'max:80'],
            'reorder_level' => ['sometimes', 'numeric', 'min:0'],
            'cost_per_unit' => ['sometimes', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'opening_quantity' => ['sometimes', 'numeric', 'min:0'],
        ];
    }
}
