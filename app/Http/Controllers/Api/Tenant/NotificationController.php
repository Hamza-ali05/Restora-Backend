<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request, NotificationService $notifications): JsonResponse
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'unread' => ['nullable', 'boolean'],
        ]);

        $page = $notifications->listForUser(
            $request->user(),
            (int) $request->integer('per_page', 30),
            $request->filled('from') ? $request->date('from')->startOfDay() : null,
            $request->filled('to') ? $request->date('to')->endOfDay() : null,
            $request->boolean('unread'),
        );

        return response()->json([
            'notifications' => collect($page->items())->map(fn (AppNotification $n) => [
                'id' => $n->id,
                'type' => $n->type->value,
                'title' => $n->title,
                'body' => $n->body,
                'severity' => $n->severity->value,
                'data' => $n->data,
                'order_id' => $n->order_id,
                'table_id' => $n->table_id,
                'read_at' => $n->read_at,
                'created_at' => $n->created_at,
            ])->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
            ],
            'unread_count' => $notifications->unreadCount($request->user()),
        ]);
    }

    public function unreadCount(Request $request, NotificationService $notifications): JsonResponse
    {
        return response()->json([
            'unread_count' => $notifications->unreadCount($request->user()),
        ]);
    }

    public function markRead(
        Request $request,
        AppNotification $notification,
        NotificationService $notifications,
    ): JsonResponse {
        $updated = $notifications->markRead($notification, $request->user());

        return response()->json([
            'notification' => [
                'id' => $updated->id,
                'read_at' => $updated->read_at,
            ],
        ]);
    }

    public function markAllRead(Request $request, NotificationService $notifications): JsonResponse
    {
        $count = $notifications->markAllRead($request->user());

        return response()->json(['marked' => $count]);
    }
}
