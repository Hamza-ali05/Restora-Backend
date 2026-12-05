<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Models\QueueEntry;
use App\Models\Tenant;
use App\Services\SeatingEngine;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class RestaurantQrController extends Controller
{
    public function __construct(
        protected SeatingEngine $engine,
    ) {}

    public function show(string $restaurantQrToken): JsonResponse
    {
        $tenant = $this->resolveTenant($restaurantQrToken);

        $waiting = QueueEntry::query()->waiting()->count();
        $walkIn = $this->engine->walkInAvailable(1);

        return response()->json([
            'restaurant' => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'logo' => $tenant->logoUrl(),
                'full_address' => $tenant->full_address,
                'games_enabled' => (bool) $tenant->games_enabled,
                'show_table_label_in_games' => (bool) $tenant->show_table_label_in_games,
            ],
            'walk_in_available' => $walkIn,
            'wait_summary' => [
                'waiting_count' => $waiting,
                'typical_wait_minutes' => [
                    'min' => (int) config('restora.turnaround.prep_min') + (int) config('restora.turnaround.dine_min'),
                    'max' => (int) config('restora.turnaround.prep_max') + (int) config('restora.turnaround.dine_max'),
                ],
            ],
        ]);
    }

    public function join(Request $request, string $restaurantQrToken): JsonResponse
    {
        $tenant = $this->resolveTenant($restaurantQrToken);

        $data = $request->validate([
            'party_size' => ['required', 'integer', 'min:1', 'max:30'],
            'guest_name' => ['nullable', 'string', 'max:120'],
            'guest_phone' => ['nullable', 'string', 'max:30'],
            'client_token' => ['nullable', 'uuid'],
        ]);

        $clientToken = $data['client_token']
            ?? $request->header('X-Queue-Client-Token')
            ?? $request->cookie('queue_client_token');

        $result = $this->engine->join(
            $tenant,
            (int) $data['party_size'],
            $data['guest_name'] ?? null,
            $data['guest_phone'] ?? null,
            is_string($clientToken) && $clientToken !== '' ? $clientToken : null,
        );

        $entry = $result['entry'];
        $position = $this->engine->position($entry);

        return response()->json([
            'mode' => $result['mode'],
            'message' => $result['message'],
            'walk_in_available' => $result['walk_in_available'],
            'queue_token' => $entry->queue_token,
            'client_token' => $entry->client_token,
            'entry' => $entry->publicPayload($position),
            'suggested_table' => $result['suggested_table'],
        ], 201);
    }

    protected function resolveTenant(string $restaurantQrToken): Tenant
    {
        if (! Str::isUuid($restaurantQrToken)) {
            abort(422, 'Invalid restaurant QR token.');
        }

        $tenant = Tenant::query()
            ->where('restaurant_qr_token', $restaurantQrToken)
            ->where('is_active', true)
            ->firstOrFail();

        // If the request already resolved a different restaurant (host / X-Tenant-Slug), reject.
        $current = TenantContext::tenant();
        if ($current && $current->id !== $tenant->id) {
            abort(404);
        }

        TenantContext::set($tenant);

        return $tenant;
    }
}
