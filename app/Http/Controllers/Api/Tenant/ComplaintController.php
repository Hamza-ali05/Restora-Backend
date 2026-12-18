<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Enums\ComplaintPriority;
use App\Enums\ComplaintStatus;
use App\Enums\ComplaintType;
use App\Http\Controllers\Controller;
use App\Http\Resources\ComplaintPayload;
use App\Models\Complaint;
use App\Services\ComplaintService;
use App\Support\ManagerFloorScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ComplaintController extends Controller
{
    public function index(Request $request, ComplaintService $complaints): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(ComplaintStatus::values())],
            'type' => ['sometimes', Rule::in(ComplaintType::values())],
            'floor_id' => ['sometimes', 'uuid'],
        ]);

        $scopedFloorIds = ManagerFloorScope::ids($request->user());
        if ($scopedFloorIds !== []) {
            $filters['floor_id'] = isset($filters['floor_id']) && in_array($filters['floor_id'], $scopedFloorIds, true)
                ? $filters['floor_id']
                : $scopedFloorIds;
        }

        $page = $complaints->list($filters);

        return response()->json([
            'complaints' => collect($page->items())->map(fn (Complaint $c) => ComplaintPayload::make($c))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function show(Complaint $complaint): JsonResponse
    {
        $this->assertComplaintFloor($complaint);

        return response()->json(['complaint' => ComplaintPayload::make($complaint)]);
    }

    public function update(Request $request, Complaint $complaint, ComplaintService $complaints): JsonResponse
    {
        $this->assertComplaintFloor($complaint);

        $data = $request->validate([
            'status' => ['sometimes', Rule::in(ComplaintStatus::values())],
            'priority' => ['sometimes', Rule::in(ComplaintPriority::values())],
            'assigned_to' => ['sometimes', 'nullable', 'uuid', 'exists:users,id'],
        ]);

        $updated = $complaints->assignOrUpdate($complaint, $request->user(), $data);

        return response()->json(['complaint' => ComplaintPayload::make($updated)]);
    }

    public function resolve(Request $request, Complaint $complaint, ComplaintService $complaints): JsonResponse
    {
        $this->assertComplaintFloor($complaint);

        $data = $request->validate([
            'resolution_note' => ['required', 'string', 'max:2000'],
            'action' => ['sometimes', Rule::in(['none', 'remove_item'])],
            'order_item_id' => ['nullable', 'uuid', 'required_if:action,remove_item'],
            'acknowledge_waste' => ['sometimes', 'boolean'],
        ]);

        $updated = $complaints->resolve($complaint, $request->user(), $data);

        return response()->json(['complaint' => ComplaintPayload::make($updated)]);
    }

    protected function assertComplaintFloor(Complaint $complaint): void
    {
        $complaint->loadMissing('diningTable');
        if ($complaint->diningTable) {
            ManagerFloorScope::assertTableAccessible($complaint->diningTable, request()->user());
        }
    }
}
