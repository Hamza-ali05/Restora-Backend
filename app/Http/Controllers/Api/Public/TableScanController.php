<?php

namespace App\Http\Controllers\Api\Public;

use App\Enums\QueueEntryStatus;
use App\Enums\TableStatus;
use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Models\QueueEntry;
use App\Models\Tenant;
use App\Services\SeatingEngine;
use App\Services\TableSessionService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class TableScanController extends Controller
{
    public function __construct(
        protected TableSessionService $sessions,
        protected SeatingEngine $engine,
    ) {}

    public function __invoke(Request $request, string $qrToken): JsonResponse
    {
        $tenant = TenantContext::tenant();
        abort_unless($tenant, 404);

        if (! Str::isUuid($qrToken)) {
            abort(422, 'Invalid table QR token.');
        }

        $table = DiningTable::query()
            ->with(['mergedInto', 'mergedTables'])
            ->where('qr_token', $qrToken)
            ->first();

        if (! $table) {
            abort(404, 'Table QR not found.');
        }

        if (! $table->is_active) {
            return response()->json([
                'message' => 'This table is deactivated. Ask staff to activate it before scanning.',
                'errors' => [
                    'qr_token' => ['Table is deactivated.'],
                ],
                'table_inactive' => true,
            ], 422);
        }

        if ($table->status === TableStatus::OutOfService) {
            return response()->json([
                'message' => 'This table is out of service right now.',
                'errors' => [
                    'qr_token' => ['Table is out of service.'],
                ],
            ], 422);
        }

        if ($table->isQrSuspended()) {
            $primaryLabel = $table->mergedInto?->label ?? 'the primary table';

            return response()->json([
                'message' => "This table’s QR is suspended while merged into {$primaryLabel}. Please scan {$primaryLabel} instead.",
                'errors' => [
                    'qr_token' => ["QR suspended — use {$primaryLabel}."],
                ],
                'qr_suspended' => true,
                'merged_into' => $table->mergedInto ? [
                    'id' => $table->mergedInto->id,
                    'label' => $table->mergedInto->label,
                ] : null,
            ], 422);
        }

        $wasAvailable = $table->status === TableStatus::Available;

        $guestToken = $request->string('guest_token')->toString()
            ?: $request->header('X-Guest-Token');

        $queueToken = $request->string('queue_token')->toString()
            ?: $request->header('X-Queue-Token');

        $queueNotice = null;
        $queueEntry = null;
        $shouldSeat = false;

        if (is_string($queueToken) && $queueToken !== '') {
            $queueEntry = QueueEntry::query()
                ->where('queue_token', $queueToken)
                ->whereIn('status', [QueueEntryStatus::Waiting, QueueEntryStatus::Assigned])
                ->first();

            if ($queueEntry) {
                $matches = $queueEntry->assigned_table_id === $table->id;
                $allowAnyFree = (bool) config('restora.queue.allow_any_free_table_on_scan', true);

                if ($matches) {
                    $shouldSeat = true;
                } elseif ($allowAnyFree && $wasAvailable) {
                    $shouldSeat = true;
                    $queueNotice = 'This is not your assigned table, but it is free — you may sit here.';
                } else {
                    $assignedLabel = $queueEntry->assignedTable?->label ?? 'your assigned table';
                    $queueNotice = "This is not your assigned table. Please find {$assignedLabel}.";
                }
            }
        }

        $session = $this->sessions->openOrReuse(
            $table,
            is_string($guestToken) && $guestToken !== '' ? $guestToken : null,
        );

        if ($queueEntry && $shouldSeat) {
            if ($queueEntry->assigned_table_id !== $table->id) {
                $queueEntry->forceFill(['assigned_table_id' => $table->id])->save();
            }
            $this->engine->seat($queueEntry, $session);
            $session = $session->fresh(['diningTable']);
        }

        return response()->json([
            'restaurant' => $this->restaurantPayload($tenant),
            'table' => [
                'id' => $table->id,
                'code' => $table->code,
                'label' => $table->label,
                'capacity' => $table->effectiveCapacity(),
            ],
            'session' => $session->publicPayload(),
            'requires_party_size' => $session->requiresPartySize(),
            'queue_notice' => $queueNotice,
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
            'address_line_1' => $tenant->address_line_1,
            'address_line_2' => $tenant->address_line_2,
            'full_address' => $tenant->full_address,
            'location' => $tenant->full_address,
            'logo' => $tenant->logoUrl(),
            'games_enabled' => (bool) $tenant->games_enabled,
            'show_table_label_in_games' => (bool) $tenant->show_table_label_in_games,
        ];
    }
}
