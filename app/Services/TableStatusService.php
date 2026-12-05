<?php

namespace App\Services;

use App\Contracts\ActivityRecorder;
use App\Enums\NotificationSeverity;
use App\Enums\NotificationType;
use App\Enums\TableStatus;
use App\Enums\UserRole;
use App\Events\TableOccupancyChanged;
use App\Models\DiningTable;
use Illuminate\Support\Facades\DB;

class TableStatusService
{
    public function __construct(
        protected ActivityRecorder $activity,
        protected NotificationService $notifications,
        protected BroadcastDispatcher $broadcasts,
    ) {}

    public function markOccupied(DiningTable $table): DiningTable
    {
        return $this->transition($table, TableStatus::Occupied);
    }

    public function markCleaning(DiningTable $table): DiningTable
    {
        return $this->transition($table, TableStatus::Cleaning);
    }

    public function markAvailable(DiningTable $table): DiningTable
    {
        return $this->transition($table, TableStatus::Available);
    }

    public function transition(DiningTable $table, TableStatus $status): DiningTable
    {
        return DB::transaction(function () use ($table, $status) {
            /** @var DiningTable $locked */
            $locked = DiningTable::query()
                ->whereKey($table->id)
                ->lockForUpdate()
                ->firstOrFail();

            $from = $locked->status?->value;

            if ($locked->status === $status) {
                return $locked;
            }

            $locked->forceFill([
                'status' => $status,
                'status_changed_at' => now(),
            ])->save();

            $this->activity->record('table.status_changed', $locked, [
                'from' => $from,
                'to' => $status->value,
            ]);

            $fresh = $locked->fresh(['floor', 'tenant']);

            if (in_array($status, [TableStatus::Available, TableStatus::Cleaning], true)) {
                TableOccupancyChanged::dispatch($fresh);
            }

            if ($status === TableStatus::Available) {
                $this->notifications->notifyRole(
                    $fresh->tenant_id,
                    [UserRole::Manager, UserRole::Admin, UserRole::SuperAdmin],
                    NotificationType::TableFree,
                    'Table free',
                    'Table '.$fresh->code.' is now available.',
                    NotificationSeverity::Info,
                    ['table_code' => $fresh->code],
                    'table_free:'.$fresh->id.':'.now()->timestamp,
                    null,
                    $fresh->id,
                );
            }

            $this->broadcasts->tableStatusChanged(
                $fresh,
                is_string($from) ? $from : null,
                $status->value,
            );

            return $fresh;
        });
    }
}
