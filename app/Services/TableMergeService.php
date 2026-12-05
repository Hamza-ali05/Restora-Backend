<?php

namespace App\Services;

use App\Contracts\ActivityRecorder;
use App\Models\DiningTable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TableMergeService
{
    public function __construct(
        protected ActivityRecorder $activity,
    ) {}

    public function merge(DiningTable $primary, DiningTable $secondary): DiningTable
    {
        if ($primary->id === $secondary->id) {
            throw ValidationException::withMessages([
                'secondary_table_id' => ['A table cannot be merged with itself.'],
            ]);
        }

        return DB::transaction(function () use ($primary, $secondary) {
            /** @var DiningTable $primary */
            $primary = DiningTable::query()->whereKey($primary->id)->lockForUpdate()->firstOrFail();
            /** @var DiningTable $secondary */
            $secondary = DiningTable::query()->whereKey($secondary->id)->lockForUpdate()->firstOrFail();

            if ($primary->merged_into_table_id) {
                throw ValidationException::withMessages([
                    'primary_table_id' => ['Unmerge this table before using it as the primary.'],
                ]);
            }

            if ($secondary->merged_into_table_id) {
                throw ValidationException::withMessages([
                    'secondary_table_id' => ['That table is already merged into another table.'],
                ]);
            }

            if ($secondary->mergedTables()->exists()) {
                throw ValidationException::withMessages([
                    'secondary_table_id' => ['Unmerge tables from that table before merging it into another.'],
                ]);
            }

            if ($secondary->hasOpenSession()) {
                throw ValidationException::withMessages([
                    'secondary_table_id' => ['Cannot merge a table while a guest session is open on it.'],
                ]);
            }

            $secondary->forceFill([
                'merged_into_table_id' => $primary->id,
                'merged_at' => now(),
            ])->save();

            $this->activity->record('table.merged', $primary, [
                'primary_id' => $primary->id,
                'primary_label' => $primary->label,
                'secondary_id' => $secondary->id,
                'secondary_label' => $secondary->label,
                'effective_capacity' => $primary->fresh(['mergedTables'])->effectiveCapacity(),
            ]);

            return $primary->fresh(['floor', 'tenant', 'mergedTables', 'mergedInto']);
        });
    }

    public function unmerge(DiningTable $secondary): DiningTable
    {
        return DB::transaction(function () use ($secondary) {
            /** @var DiningTable $secondary */
            $secondary = DiningTable::query()->whereKey($secondary->id)->lockForUpdate()->firstOrFail();

            if (! $secondary->merged_into_table_id) {
                throw ValidationException::withMessages([
                    'table' => ['This table is not merged into another table.'],
                ]);
            }

            $primaryId = $secondary->merged_into_table_id;
            $primaryLabel = DiningTable::query()->whereKey($primaryId)->value('label');

            $secondary->forceFill([
                'merged_into_table_id' => null,
                'merged_at' => null,
            ])->save();

            $this->activity->record('table.unmerged', $secondary, [
                'secondary_id' => $secondary->id,
                'secondary_label' => $secondary->label,
                'primary_id' => $primaryId,
                'primary_label' => $primaryLabel,
            ]);

            return $secondary->fresh(['floor', 'tenant', 'mergedTables', 'mergedInto']);
        });
    }
}
