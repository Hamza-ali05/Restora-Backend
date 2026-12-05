<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class InventoryStockActionRequest extends FormRequest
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
        $action = $this->route()?->getActionMethod();

        $rules = [
            'quantity' => ['required', 'numeric'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'idempotency_key' => ['sometimes', 'nullable', 'string', 'max:120'],
        ];

        if ($action === 'purchase') {
            $rules['quantity'][] = 'gt:0';
            $rules['unit_cost'] = ['sometimes', 'nullable', 'numeric', 'min:0'];
        } elseif ($action === 'waste') {
            $rules['quantity'][] = 'gt:0';
        } else {
            $rules['quantity'][] = 'not_in:0';
        }

        return $rules;
    }
}
