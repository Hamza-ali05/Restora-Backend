<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Models\TableSession;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TableScanController extends Controller
{
    public function __invoke(Request $request, string $qrToken): JsonResponse
    {
        $tenant = TenantContext::tenant();
        abort_unless($tenant, 404);

        $table = DiningTable::query()
            ->where('qr_token', $qrToken)
            ->where('is_active', true)
            ->firstOrFail();

        $guestToken = $request->string('guest_token')->toString()
            ?: $request->header('X-Guest-Token');

        $session = DB::transaction(function () use ($table, $tenant, $guestToken) {
            if (is_string($guestToken) && $guestToken !== '') {
                $existing = TableSession::query()
                    ->where('guest_token', $guestToken)
                    ->where('dining_table_id', $table->id)
                    ->where('status', 'open')
                    ->first();

                if ($existing) {
                    return $existing->load('diningTable');
                }
            }

            return TableSession::query()->create([
                'tenant_id' => $tenant->id,
                'dining_table_id' => $table->id,
                'guest_token' => (string) Str::uuid(),
                'status' => 'open',
                'opened_at' => now(),
            ])->load('diningTable');
        });

        return response()->json([
            'restaurant' => $this->restaurantPayload($tenant),
            'table' => [
                'id' => $table->id,
                'code' => $table->code,
                'label' => $table->label,
                'capacity' => $table->capacity,
            ],
            'session' => $session->publicPayload(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function restaurantPayload(Tenant $tenant): array
    {
        return [
            'id' => $tenant->id,
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'location' => $tenant->location,
            'logo' => $tenant->logoUrl(),
        ];
    }
}
