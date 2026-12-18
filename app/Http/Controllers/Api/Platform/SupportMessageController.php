<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Models\SupportMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SupportMessageController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status');

        $query = SupportMessage::query()->orderByDesc('created_at');

        if (is_string($status) && $status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        $messages = $query->get()->map(fn (SupportMessage $m) => $this->payload($m));

        return response()->json([
            'messages' => $messages,
            'unread_count' => SupportMessage::unreadCount(),
        ]);
    }

    public function unreadCount(): JsonResponse
    {
        return response()->json([
            'unread_count' => SupportMessage::unreadCount(),
        ]);
    }

    public function stats(): JsonResponse
    {
        $counts = SupportMessage::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return response()->json([
            'new' => (int) ($counts['new'] ?? 0),
            'read' => (int) ($counts['read'] ?? 0),
            'resolved' => (int) ($counts['resolved'] ?? 0),
        ]);
    }

    public function markAllRead(): JsonResponse
    {
        $marked = SupportMessage::query()->where('status', 'new')->update(['status' => 'read']);

        return response()->json([
            'marked' => $marked,
            'unread_count' => SupportMessage::unreadCount(),
        ]);
    }

    public function show(SupportMessage $supportMessage): JsonResponse
    {
        // Opening a message no longer changes its status — staff mark it read/resolved explicitly.
        return response()->json([
            'message' => $this->payload($supportMessage->fresh()),
            'unread_count' => SupportMessage::unreadCount(),
        ]);
    }

    public function update(Request $request, SupportMessage $supportMessage): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['read', 'resolved'])],
        ]);

        $supportMessage->update($data);

        return response()->json([
            'message' => $this->payload($supportMessage->fresh()),
            'unread_count' => SupportMessage::unreadCount(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(SupportMessage $m): array
    {
        return [
            'id' => $m->id,
            'name' => $m->name,
            'email' => $m->email,
            'message' => $m->message,
            'status' => $m->status,
            'tenant_id' => $m->tenant_id,
            'created_at' => $m->created_at,
            'updated_at' => $m->updated_at,
        ];
    }
}
