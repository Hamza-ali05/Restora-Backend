<?php

namespace App\Http\Requests\Tenant;

use App\Support\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkStoreDiningTablesRequest extends FormRequest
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

        return [
            'floor_id' => [
                'required',
                'uuid',
                Rule::exists('floors', 'id')->where(fn ($q) => $q->where('tenant_id', $tenantId)->whereNull('deleted_at')),
            ],
            'prefix' => ['sometimes', 'string', 'max:20'],
            'start' => ['required', 'integer', 'min:1', 'max:9999'],
            'count' => ['required', 'integer', 'min:1', 'max:100'],
            'capacity' => ['required', 'integer', 'min:1', 'max:30'],
        ];
    }
}
