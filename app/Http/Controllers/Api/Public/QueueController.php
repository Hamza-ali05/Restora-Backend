<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Models\QueueEntry;
use App\Services\SeatingEngine;
use Illuminate\Http\JsonResponse;

class QueueController extends Controller
{
    public function __construct(
        protected SeatingEngine $engine,
    ) {}

    public function show(string $queueToken): JsonResponse
    {
        $entry = QueueEntry::query()
            ->where('queue_token', $queueToken)
            ->with(['assignedTable.floor'])
            ->firstOrFail();

        return response()->json([
            'entry' => $entry->publicPayload($this->engine->position($entry)),
        ]);
    }

    public function cancel(string $queueToken): JsonResponse
    {
        $entry = QueueEntry::query()
            ->where('queue_token', $queueToken)
            ->firstOrFail();

        $entry = $this->engine->cancel($entry);

        return response()->json([
            'entry' => $entry->publicPayload(null),
        ]);
    }
}
