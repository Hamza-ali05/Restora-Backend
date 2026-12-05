<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Contracts\ActivityRecorder;
use App\Enums\TableStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\BulkStoreDiningTablesRequest;
use App\Http\Requests\Tenant\MergeDiningTablesRequest;
use App\Http\Requests\Tenant\StoreDiningTableRequest;
use App\Http\Requests\Tenant\UpdateDiningTableRequest;
use App\Http\Requests\Tenant\UpdateTableStatusRequest;
use App\Models\DiningTable;
use App\Services\TableMergeService;
use App\Services\TableStatusService;
use App\Support\ManagerFloorScope;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DiningTableController extends Controller
{
    public function __construct(
        protected TableStatusService $tableStatuses,
        protected TableMergeService $merges,
        protected ActivityRecorder $activity,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = DiningTable::query()
            ->with(['floor', 'mergedInto', 'mergedTables'])
            ->orderBy('label');

        ManagerFloorScope::constrainDiningTables($query, $request->user());

        if ($request->filled('floor_id')) {
            $requestedFloor = $request->string('floor_id')->toString();
            ManagerFloorScope::assertFloorIdAllowed($requestedFloor, $request->user());
            $query->where('floor_id', $requestedFloor);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        $tables = $query->get()->map(fn (DiningTable $table) => $this->payload($table));

        return response()->json(['tables' => $tables]);
    }

    public function store(StoreDiningTableRequest $request): JsonResponse
    {
        $data = $request->validated();
        ManagerFloorScope::assertFloorIdAllowed($data['floor_id'] ?? null, $request->user());
        $label = $data['label'];
        $code = $data['code'] ?? $label;

        $table = DiningTable::query()->create([
            'tenant_id' => TenantContext::id(),
            'floor_id' => $data['floor_id'],
            'code' => $code,
            'label' => $label,
            'capacity' => $data['capacity'],
            'qr_token' => (string) Str::uuid(),
            'is_active' => $data['is_active'] ?? true,
            'status' => TableStatus::from($data['status'] ?? TableStatus::Available->value),
            'status_changed_at' => now(),
        ]);

        $this->activity->record('table.created', $table, [
            'label' => $table->label,
            'code' => $table->code,
            'floor_id' => $table->floor_id,
            'capacity' => $table->capacity,
        ]);

        return response()->json(['table' => $this->payload($table->load(['floor', 'tenant']))], 201);
    }

    public function bulkStore(BulkStoreDiningTablesRequest $request): JsonResponse
    {
        $data = $request->validated();
        ManagerFloorScope::assertFloorIdAllowed($data['floor_id'] ?? null, $request->user());
        $prefix = $data['prefix'] ?? 'T-';
        $start = (int) $data['start'];
        $count = (int) $data['count'];
        $tenantId = TenantContext::id();
        $created = [];

        try {
            DB::transaction(function () use ($data, $prefix, $start, $count, $tenantId, &$created) {
                for ($i = 0; $i < $count; $i++) {
                    $label = $prefix.($start + $i);

                    $table = DiningTable::query()->create([
                        'tenant_id' => $tenantId,
                        'floor_id' => $data['floor_id'],
                        'code' => $label,
                        'label' => $label,
                        'capacity' => $data['capacity'],
                        'qr_token' => (string) Str::uuid(),
                        'is_active' => true,
                        'status' => TableStatus::Available,
                        'status_changed_at' => now(),
                    ]);

                    $created[] = $table;
                    $this->activity->record('table.created', $table, [
                        'label' => $table->label,
                        'code' => $table->code,
                        'floor_id' => $table->floor_id,
                        'capacity' => $table->capacity,
                        'bulk' => true,
                    ]);
                }
            });
        } catch (QueryException $e) {
            throw ValidationException::withMessages([
                'label' => ['One or more table labels already exist on this floor (or codes clash). Adjust prefix/start and try again.'],
            ]);
        }

        $payloads = collect($created)
            ->map(fn (DiningTable $table) => $this->payload($table->load(['floor', 'tenant'])))
            ->values()
            ->all();

        return response()->json(['tables' => $payloads], 201);
    }

    public function update(UpdateDiningTableRequest $request, DiningTable $diningTable): JsonResponse
    {
        ManagerFloorScope::assertTableAccessible($diningTable, $request->user());
        $data = $request->validated();
        if (array_key_exists('floor_id', $data)) {
            ManagerFloorScope::assertFloorIdAllowed($data['floor_id'], $request->user());
        }
        $before = $diningTable->only(['label', 'code', 'floor_id', 'capacity', 'is_active', 'status']);

        if (isset($data['status'])) {
            $status = TableStatus::from($data['status']);
            unset($data['status']);
            $diningTable->fill($data)->save();
            $diningTable = $this->tableStatuses->transition($diningTable, $status);
        } else {
            $diningTable->fill($data)->save();
            $diningTable = $diningTable->fresh(['floor', 'tenant']);
        }

        $after = $diningTable->only(['label', 'code', 'floor_id', 'capacity', 'is_active', 'status']);
        if ($after['status'] instanceof TableStatus) {
            $after['status'] = $after['status']->value;
        }
        if ($before['status'] instanceof TableStatus) {
            $before['status'] = $before['status']->value;
        }

        $this->activity->record('table.updated', $diningTable, [
            'before' => $before,
            'after' => $after,
        ]);

        return response()->json(['table' => $this->payload($diningTable)]);
    }

    public function destroy(DiningTable $diningTable): JsonResponse
    {
        ManagerFloorScope::assertTableAccessible($diningTable, request()->user());

        if ($diningTable->hasOpenSession()) {
            throw ValidationException::withMessages([
                'table' => ['Cannot delete a table while a guest session is open.'],
            ]);
        }

        if ($diningTable->merged_into_table_id || $diningTable->mergedTables()->exists()) {
            throw ValidationException::withMessages([
                'table' => ['Unmerge this table before deleting it.'],
            ]);
        }

        $snapshot = $diningTable->only(['id', 'label', 'code', 'floor_id']);
        $diningTable->delete();

        $this->activity->record('table.deleted', null, [
            'subject_type' => DiningTable::class,
            'subject_id' => $snapshot['id'],
            'subject_label' => $snapshot['label'] ?? $snapshot['code'] ?? null,
            'properties' => ['deleted' => $snapshot],
        ]);

        return response()->json(['ok' => true]);
    }

    public function merge(MergeDiningTablesRequest $request): JsonResponse
    {
        $data = $request->validated();
        $primary = DiningTable::query()->findOrFail($data['primary_table_id']);
        $secondary = DiningTable::query()->findOrFail($data['secondary_table_id']);
        ManagerFloorScope::assertTableAccessible($primary, $request->user());
        ManagerFloorScope::assertTableAccessible($secondary, $request->user());

        $table = $this->merges->merge($primary, $secondary);

        return response()->json([
            'table' => $this->payload($table),
            'secondary' => $this->payload($secondary->fresh(['floor', 'tenant', 'mergedInto', 'mergedTables'])),
        ]);
    }

    public function unmerge(DiningTable $diningTable): JsonResponse
    {
        ManagerFloorScope::assertTableAccessible($diningTable, request()->user());
        $table = $this->merges->unmerge($diningTable);

        return response()->json(['table' => $this->payload($table)]);
    }

    public function updateStatus(UpdateTableStatusRequest $request, DiningTable $diningTable): JsonResponse
    {
        ManagerFloorScope::assertTableAccessible($diningTable, $request->user());
        $status = TableStatus::from($request->validated('status'));
        $table = $this->tableStatuses->transition($diningTable, $status);

        return response()->json(['table' => $this->payload($table->loadMissing(['mergedInto', 'mergedTables']))]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(DiningTable $table): array
    {
        $table->loadMissing(['tenant', 'floor', 'mergedInto', 'mergedTables']);

        return [
            'id' => $table->id,
            'floor_id' => $table->floor_id,
            'floor' => $table->floor ? [
                'id' => $table->floor->id,
                'name' => $table->floor->name,
                'sort_order' => $table->floor->sort_order,
            ] : null,
            'code' => $table->code,
            'label' => $table->label,
            'capacity' => $table->capacity,
            'effective_capacity' => $table->effectiveCapacity(),
            'qr_token' => $table->qr_token,
            'qr_path' => $table->publicScanPath(),
            'qr_url' => $table->publicScanUrl(),
            'qr_suspended' => $table->isQrSuspended(),
            'merged_into_table_id' => $table->merged_into_table_id,
            'merged_into' => $table->mergedInto ? [
                'id' => $table->mergedInto->id,
                'label' => $table->mergedInto->label,
            ] : null,
            'merged_tables' => $table->mergedTables
                ->map(fn (DiningTable $member) => [
                    'id' => $member->id,
                    'label' => $member->label,
                    'capacity' => $member->capacity,
                ])
                ->values()
                ->all(),
            'merged_at' => $table->merged_at,
            'is_active' => $table->is_active,
            'status' => $table->status?->value ?? TableStatus::Available->value,
            'status_label' => $table->status?->label() ?? TableStatus::Available->label(),
            'status_changed_at' => $table->status_changed_at,
        ];
    }
}
