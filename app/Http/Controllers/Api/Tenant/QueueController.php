<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Enums\QueueEntryStatus;
use App\Enums\TableStatus;
use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Models\QueueEntry;
use App\Services\SeatingEngine;
use App\Services\TableStatusService;
use App\Support\ManagerFloorScope;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class QueueController extends Controller
{
    public function __construct(
        protected SeatingEngine $engine,
        protected TableStatusService $tableStatuses,
    ) {}

    public function index(): JsonResponse
    {
        $query = QueueEntry::query()
            ->with(['assignedTable.floor'])
            ->whereIn('status', [
                QueueEntryStatus::Waiting,
                QueueEntryStatus::Assigned,
            ])
            ->orderBy('created_at');

        ManagerFloorScope::constrainQueueEntries($query, request()->user());

        $entries = $query
            ->get()
            ->map(fn (QueueEntry $entry) => $entry->publicPayload($this->engine->position($entry)))
            ->values();

        return response()->json(['entries' => $entries]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenant = TenantContext::tenant();
        abort_unless($tenant, 404);

        $data = $request->validate([
            'party_size' => ['required', 'integer', 'min:1', 'max:30'],
            'guest_name' => ['nullable', 'string', 'max:120'],
            'guest_phone' => ['nullable', 'string', 'max:30'],
            'table_id' => [
                'nullable',
                'uuid',
                Rule::exists('dining_tables', 'id')->where(
                    fn ($q) => $q->where('tenant_id', TenantContext::id()),
                ),
            ],
            'reserved_from' => ['required_with:table_id', 'nullable', 'date'],
            'reserved_until' => ['required_with:table_id', 'nullable', 'date', 'after:reserved_from'],
        ]);

        if (! empty($data['table_id'])) {
            $table = DiningTable::query()->with('mergedTables')->whereKey($data['table_id'])->firstOrFail();
            ManagerFloorScope::assertTableAccessible($table, $request->user());

            if ($table->merged_into_table_id) {
                throw ValidationException::withMessages([
                    'table_id' => ['This table is merged into another table. Reserve the primary table instead.'],
                ]);
            }
            if ($table->effectiveCapacity() < (int) $data['party_size']) {
                throw ValidationException::withMessages([
                    'table_id' => ['This table is too small for the party.'],
                ]);
            }
            if (! in_array($table->status, [TableStatus::Available, TableStatus::Cleaning, TableStatus::Reserved], true)) {
                throw ValidationException::withMessages([
                    'table_id' => ['This table is not available to reserve right now.'],
                ]);
            }

            $from = CarbonImmutable::parse($data['reserved_from']);
            $until = CarbonImmutable::parse($data['reserved_until']);

            $result = $this->engine->reserveWalkIn(
                $tenant,
                $table,
                (int) $data['party_size'],
                $from,
                $until,
                $data['guest_name'] ?? null,
                $data['guest_phone'] ?? null,
            );

            if ($table->status !== TableStatus::Reserved) {
                $this->tableStatuses->transition($table, TableStatus::Reserved);
            }

            $entry = $result['entry']->fresh(['assignedTable.floor']);
        } else {
            $result = $this->engine->join(
                $tenant,
                (int) $data['party_size'],
                $data['guest_name'] ?? null,
                $data['guest_phone'] ?? null,
                null,
            );
            $entry = $result['entry'];
        }

        return response()->json([
            'mode' => $result['mode'],
            'message' => $result['message'],
            'entry' => $entry->publicPayload($this->engine->position($entry)),
        ], 201);
    }

    public function assign(Request $request, QueueEntry $entry): JsonResponse
    {
        $data = $request->validate([
            'table_id' => [
                'required',
                'uuid',
                Rule::exists('dining_tables', 'id')->where(
                    fn ($q) => $q->where('tenant_id', TenantContext::id()),
                ),
            ],
        ]);

        $table = DiningTable::query()->with('mergedTables')->whereKey($data['table_id'])->firstOrFail();
        ManagerFloorScope::assertTableAccessible($table, $request->user());
        if ($table->merged_into_table_id) {
            throw ValidationException::withMessages([
                'table_id' => ['This table is merged into another table. Assign the primary table instead.'],
            ]);
        }
        if ($table->effectiveCapacity() < $entry->party_size) {
            throw ValidationException::withMessages([
                'table_id' => ['This table is too small for the party.'],
            ]);
        }

        $entry = $this->engine->assignTable($entry, $table, soft: false);

        return response()->json([
            'entry' => $entry->publicPayload($this->engine->position($entry)),
        ]);
    }

    public function seat(QueueEntry $entry): JsonResponse
    {
        $entry = $this->engine->seat($entry);

        return response()->json([
            'entry' => $entry->publicPayload(null),
        ]);
    }

    public function noShow(QueueEntry $entry): JsonResponse
    {
        $entry = $this->engine->markNoShow($entry);

        return response()->json([
            'entry' => $entry->publicPayload(null),
        ]);
    }

    public function cancel(QueueEntry $entry): JsonResponse
    {
        $entry = $this->engine->cancel($entry);

        return response()->json([
            'entry' => $entry->publicPayload(null),
        ]);
    }
}
