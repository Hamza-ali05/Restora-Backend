<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DiningTableController extends Controller
{
    public function index(): JsonResponse
    {
        $tables = DiningTable::query()
            ->orderBy('code')
            ->get()
            ->map(fn (DiningTable $table) => $this->payload($table));

        return response()->json(['tables' => $tables]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenantId = TenantContext::id();

        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', Rule::unique('dining_tables', 'code')->where('tenant_id', $tenantId)],
            'label' => ['required', 'string', 'max:120'],
            'capacity' => ['required', 'integer', 'min:1', 'max:30'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $table = DiningTable::query()->create([
            'tenant_id' => $tenantId,
            'code' => $data['code'],
            'label' => $data['label'],
            'capacity' => $data['capacity'],
            'qr_token' => (string) Str::uuid(),
            'is_active' => $data['is_active'] ?? true,
        ]);

        return response()->json(['table' => $this->payload($table->load('tenant'))], 201);
    }

    public function update(Request $request, DiningTable $diningTable): JsonResponse
    {
        $data = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:40', Rule::unique('dining_tables', 'code')->where('tenant_id', TenantContext::id())->ignore($diningTable->id)],
            'label' => ['sometimes', 'required', 'string', 'max:120'],
            'capacity' => ['sometimes', 'required', 'integer', 'min:1', 'max:30'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $diningTable->fill($data)->save();

        return response()->json(['table' => $this->payload($diningTable->fresh('tenant'))]);
    }

    public function destroy(DiningTable $diningTable): JsonResponse
    {
        $diningTable->delete();

        return response()->json(['ok' => true]);
    }

    public function regenerateQr(DiningTable $diningTable): JsonResponse
    {
        $diningTable->regenerateQrToken();

        return response()->json(['table' => $this->payload($diningTable->fresh('tenant'))]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(DiningTable $table): array
    {
        $table->loadMissing('tenant');

        return [
            'id' => $table->id,
            'code' => $table->code,
            'label' => $table->label,
            'capacity' => $table->capacity,
            'qr_token' => $table->qr_token,
            'qr_path' => $table->publicScanPath(),
            'qr_url' => $table->publicScanUrl(),
            'is_active' => $table->is_active,
        ];
    }
}
