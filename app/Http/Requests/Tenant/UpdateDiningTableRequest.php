<?php

namespace App\Http\Requests\Tenant;

use App\Enums\TableStatus;
use App\Models\DiningTable;
use App\Support\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDiningTableRequest extends FormRequest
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
        $tenantId = TenantContext::id();
        /** @var DiningTable $table */
        $table = $this->route('diningTable');
        $floorId = $this->input('floor_id', $table->floor_id);

        return [
            'floor_id' => [
                'sometimes',
                'required',
                'uuid',
                Rule::exists('floors', 'id')->where(fn ($q) => $q->where('tenant_id', $tenantId)->whereNull('deleted_at')),
            ],
            'label' => [
                'sometimes',
                'required',
                'string',
                'max:120',
                Rule::unique('dining_tables', 'label')
                    ->where(fn ($q) => $q->where('tenant_id', $tenantId)->where('floor_id', $floorId))
                    ->ignore($table->id),
            ],
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:40',
                Rule::unique('dining_tables', 'code')->where(fn ($q) => $q->where('tenant_id', $tenantId))->ignore($table->id),
            ],
            'capacity' => ['sometimes', 'required', 'integer', 'min:1', 'max:30'],
            'is_active' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::in(TableStatus::values())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'label.unique' => 'A table with this label already exists on this floor.',
            'code.unique' => 'A table with this code already exists in this restaurant.',
        ];
    }
}
