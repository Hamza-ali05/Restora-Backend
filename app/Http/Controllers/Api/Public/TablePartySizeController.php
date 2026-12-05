<?php

namespace App\Http\Controllers\Api\Public;

use App\Enums\TableStatus;
use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Models\TableSession;
use App\Services\TableSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TablePartySizeController extends Controller
{
    public function __construct(
        protected TableSessionService $sessions,
    ) {}

    public function __invoke(Request $request, string $qrToken): JsonResponse
    {
        $data = $request->validate([
            'party_size' => ['required', 'integer', 'min:1', 'max:99'],
            'guest_token' => ['nullable', 'uuid'],
        ]);

        $table = DiningTable::query()
            ->with(['mergedInto', 'mergedTables'])
            ->where('qr_token', $qrToken)
            ->where('is_active', true)
            ->where('status', '!=', TableStatus::OutOfService)
            ->firstOrFail();

        if ($table->isQrSuspended()) {
            $primaryLabel = $table->mergedInto?->label ?? 'the primary table';
            throw ValidationException::withMessages([
                'qr_token' => ["This table’s QR is suspended while merged into {$primaryLabel}. Scan {$primaryLabel} instead."],
            ]);
        }

        $guestToken = $data['guest_token']
            ?? $request->header('X-Guest-Token');

        if (! is_string($guestToken) || $guestToken === '') {
            throw ValidationException::withMessages([
                'guest_token' => ['Guest token is required.'],
            ]);
        }

        $session = TableSession::query()
            ->where('dining_table_id', $table->id)
            ->where('guest_token', $guestToken)
            ->active()
            ->firstOrFail();

        $session = $this->sessions->confirmPartySize($session, (int) $data['party_size']);

        return response()->json([
            'session' => $session->publicPayload(),
            'requires_party_size' => false,
        ]);
    }
}
