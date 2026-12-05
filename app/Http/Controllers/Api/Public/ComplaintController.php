<?php

namespace App\Http\Controllers\Api\Public;

use App\Enums\ComplaintType;
use App\Http\Controllers\Controller;
use App\Http\Resources\ComplaintPayload;
use App\Models\TableSession;
use App\Services\ComplaintService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ComplaintController extends Controller
{
    public function store(Request $request, ComplaintService $complaints): JsonResponse
    {
        $data = $request->validate([
            'guest_token' => ['nullable', 'uuid'],
            'type' => ['required', Rule::in(ComplaintType::values())],
            'message' => ['required', 'string', 'max:2000'],
            'order_id' => ['nullable', 'uuid'],
        ]);

        $guestToken = $data['guest_token']
            ?? $request->query('guest_token')
            ?? $request->header('X-Guest-Token');

        if (! is_string($guestToken) || $guestToken === '') {
            return response()->json([
                'message' => 'guest_token is required.',
                'errors' => ['guest_token' => ['guest_token is required.']],
            ], 422);
        }

        $session = TableSession::query()->where('guest_token', $guestToken)->first();
        if (! $session) {
            return response()->json(['message' => 'Table session not found.'], 404);
        }

        $complaint = $complaints->createFromGuest(
            $session,
            ComplaintType::from($data['type']),
            $data['message'],
            $data['order_id'] ?? null,
        );

        return response()->json(['complaint' => ComplaintPayload::make($complaint)], 201);
    }
}
