<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Contracts\ActivityRecorder;
use App\Enums\TableStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreFloorRequest;
use App\Http\Requests\Tenant\UpdateFloorRequest;
use App\Models\Floor;
use App\Support\ManagerFloorScope;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class FloorController extends Controller
{
    public function __construct(
        protected ActivityRecorder $activity,
    ) {}

    public function index(): JsonResponse
    {
        $query = Floor::query()
            ->withCount('diningTables')
            ->with(['diningTables:id,floor_id,status'])
            ->orderBy('sort_order')
            ->orderBy('name');

        ManagerFloorScope::constrainFloors($query, request()->user());

        $floors = $query
            ->get()
            ->map(fn (Floor $floor) => $this->payload($floor));

        return response()->json(['floors' => $floors]);
    }

    public function store(StoreFloorRequest $request): JsonResponse
    {
        if (ManagerFloorScope::applies($request->user())) {
            abort(403, 'Assigned floor managers cannot create additional floors.');
        }

        $data = $request->validated();

        $floor = Floor::query()->create([
            'tenant_id' => TenantContext::id(),
            'name' => $data['name'],
            'sort_order' => $data['sort_order'] ?? 0,
            'is_active' => $data['is_active'] ?? true,
        ]);

        $this->activity->record('floor.created', $floor, [
            'name' => $floor->name,
            'sort_order' => $floor->sort_order,
            'is_active' => $floor->is_active,
        ]);

        return response()->json(['floor' => $this->payload($floor->loadCount('diningTables')->load(['diningTables:id,floor_id,status']))], 201);
    }

    public function update(UpdateFloorRequest $request, Floor $floor): JsonResponse
    {
        ManagerFloorScope::assertFloorAccessible($floor, $request->user());

        $before = $floor->only(['name', 'sort_order', 'is_active']);
        $floor->fill($request->validated())->save();

        $this->activity->record('floor.updated', $floor, [
            'before' => $before,
            'after' => $floor->only(['name', 'sort_order', 'is_active']),
        ]);

        return response()->json([
            'floor' => $this->payload($floor->fresh()->loadCount('diningTables')->load(['diningTables:id,floor_id,status'])),
        ]);
    }

    public function destroy(Floor $floor): JsonResponse
    {
        if (ManagerFloorScope::applies(request()->user())) {
            abort(403, 'Assigned floor managers cannot delete floors.');
        }

        ManagerFloorScope::assertFloorAccessible($floor, request()->user());

        $hasOpen = $floor->diningTables()
            ->whereHas('sessions', fn ($q) => $q->where('status', 'open'))
            ->exists();

        if ($hasOpen) {
            throw ValidationException::withMessages([
                'floor' => ['Cannot delete a floor while tables have open guest sessions.'],
            ]);
        }

        $snapshot = $floor->only(['id', 'name', 'sort_order', 'is_active']);
        $floor->delete();

        $this->activity->record('floor.deleted', null, [
            'subject_type' => Floor::class,
            'subject_id' => $snapshot['id'],
            'subject_label' => $snapshot['name'] ?? null,
            'properties' => ['deleted' => $snapshot],
        ]);

        return response()->json(['ok' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(Floor $floor): array
    {
        $statusCounts = [];
        foreach (TableStatus::cases() as $status) {
            $statusCounts[$status->value] = 0;
        }

        foreach ($floor->diningTables as $table) {
            $key = $table->status instanceof TableStatus ? $table->status->value : (string) $table->status;
            $statusCounts[$key] = ($statusCounts[$key] ?? 0) + 1;
        }

        return [
            'id' => $floor->id,
            'name' => $floor->name,
            'sort_order' => $floor->sort_order,
            'is_active' => $floor->is_active,
            'tables_count' => $floor->dining_tables_count ?? $floor->diningTables->count(),
            'status_counts' => $statusCounts,
            'created_at' => $floor->created_at,
            'updated_at' => $floor->updated_at,
        ];
    }
}
