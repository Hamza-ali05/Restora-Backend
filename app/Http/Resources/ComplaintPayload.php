<?php

namespace App\Http\Resources;

use App\Models\Complaint;

class ComplaintPayload
{
    /**
     * @return array<string, mixed>
     */
    public static function make(Complaint $complaint): array
    {
        $complaint->loadMissing(['diningTable.floor', 'order', 'tableSession', 'assignedToUser', 'resolvedByUser']);

        return [
            'id' => $complaint->id,
            'type' => $complaint->type->value,
            'message' => $complaint->message,
            'status' => $complaint->status->value,
            'priority' => $complaint->priority->value,
            'resolution_note' => $complaint->resolution_note,
            'resolved_at' => $complaint->resolved_at,
            'created_at' => $complaint->created_at,
            'updated_at' => $complaint->updated_at,
            'table_session_id' => $complaint->table_session_id,
            'order_id' => $complaint->order_id,
            'dining_table' => $complaint->diningTable ? [
                'id' => $complaint->diningTable->id,
                'code' => $complaint->diningTable->code,
                'label' => $complaint->diningTable->label,
                'floor_id' => $complaint->diningTable->floor_id,
                'floor' => $complaint->diningTable->floor ? [
                    'id' => $complaint->diningTable->floor->id,
                    'name' => $complaint->diningTable->floor->name,
                ] : null,
            ] : null,
            'assigned_to' => $complaint->assignedToUser ? [
                'id' => $complaint->assignedToUser->id,
                'name' => $complaint->assignedToUser->name,
            ] : null,
            'resolved_by' => $complaint->resolvedByUser ? [
                'id' => $complaint->resolvedByUser->id,
                'name' => $complaint->resolvedByUser->name,
            ] : null,
        ];
    }
}
