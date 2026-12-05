<?php

namespace App\Http\Requests\Tenant;

use App\Support\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MergeDiningTablesRequest extends FormRequest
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
            'primary_table_id' => [
                'required',
                'uuid',
                Rule::exists('dining_tables', 'id')->where(fn ($q) => $q->where('tenant_id', $tenantId)),
            ],
            'secondary_table_id' => [
                'required',
                'uuid',
                'different:primary_table_id',
                Rule::exists('dining_tables', 'id')->where(fn ($q) => $q->where('tenant_id', $tenantId)),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'secondary_table_id.different' => 'Choose a different table to merge.',
        ];
    }
}
