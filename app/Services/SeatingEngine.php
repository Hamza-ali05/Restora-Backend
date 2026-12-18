<?php

namespace App\Services;

use App\Contracts\ActivityRecorder;
use App\Enums\QueueEntryStatus;
use App\Enums\TableStatus;
use App\Models\DiningTable;
use App\Models\QueueEntry;
use App\Models\TableSession;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SeatingEngine
{
    public function __construct(
        protected TurnaroundEstimator $estimator,
        protected BroadcastDispatcher $broadcasts,
        protected ActivityRecorder $activity,
    ) {}

    /**
     * @return array{
     *   mode: 'walk_in'|'queued',
     *   entry: QueueEntry,
     *   walk_in_available: bool,
     *   suggested_table: ?array<string, mixed>,
     *   message: string
     * }
     */
    public function join(
        Tenant $tenant,
        int $partySize,
        ?string $guestName = null,
        ?string $guestPhone = null,
        ?string $clientToken = null,
        ?CarbonInterface $now = null,
    ): array {
        $now = CarbonImmutable::instance($now ?? now());

        if ($partySize < 1) {
            throw ValidationException::withMessages([
                'party_size' => ['Party size must be at least 1.'],
            ]);
        }

        return DB::transaction(function () use ($tenant, $partySize, $guestName, $guestPhone, $clientToken, $now) {
            // Serialize joins per tenant to avoid double-assigning the same free table.
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();

            if (is_string($clientToken) && $clientToken !== '') {
                $existing = QueueEntry::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('client_token', $clientToken)
                    ->active()
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    return $this->joinResult($existing, $now);
                }
            }

            $free = $this->bestAvailableTable($partySize, $now);
            if ($free) {
                $entry = QueueEntry::query()->create([
                    'tenant_id' => $tenant->id,
                    'queue_token' => (string) Str::uuid(),
                    'client_token' => $clientToken,
                    'party_size' => $partySize,
                    'guest_name' => $guestName,
                    'guest_phone' => $guestPhone,
                    'status' => QueueEntryStatus::Assigned,
                    'assigned_table_id' => $free->id,
                    'assigned_at' => $now,
                    'notified_at' => $now,
                    'hold_expires_at' => $now->addMinutes($this->softHoldMinutes()),
                    'estimated_wait_minutes_min' => 0,
                    'estimated_wait_minutes_max' => 0,
                ]);

                $loaded = $entry->load(['assignedTable.floor']);
                $this->broadcasts->queueAssigned($loaded);
                $this->activity->record('queue.joined', $loaded, [
                    'mode' => 'walk_in',
                    'party_size' => $partySize,
                    'assigned_table_id' => $free->id,
                ]);

                return [
                    'mode' => 'walk_in',
                    'entry' => $loaded,
                    'walk_in_available' => true,
                    'suggested_table' => $this->tablePayload($free),
                    'message' => 'A table is free — walk straight in to '.$free->label.'.',
                ];
            }

            $pick = $this->bestUpcomingTableForParty($partySize, $now, ignoreEntryId: null);
            $wait = $this->waitRangeForTable($pick['table'] ?? null, $now);

            $entry = QueueEntry::query()->create([
                'tenant_id' => $tenant->id,
                'queue_token' => (string) Str::uuid(),
                'client_token' => $clientToken,
                'party_size' => $partySize,
                'guest_name' => $guestName,
                'guest_phone' => $guestPhone,
                'status' => QueueEntryStatus::Waiting,
                'assigned_table_id' => $pick['table']?->id,
                'estimated_wait_minutes_min' => $wait['min'],
                'estimated_wait_minutes_max' => $wait['max'],
            ]);

            $loaded = $entry->load(['assignedTable.floor']);
            $this->broadcasts->queueUpdated($loaded);
            $this->activity->record('queue.joined', $loaded, [
                'mode' => 'queued',
                'party_size' => $partySize,
                'assigned_table_id' => $pick['table']?->id,
                'estimated_wait_minutes_min' => $wait['min'],
                'estimated_wait_minutes_max' => $wait['max'],
            ]);

            return [
                'mode' => 'queued',
                'entry' => $loaded,
                'walk_in_available' => false,
                'suggested_table' => $pick['table'] ? $this->tablePayload($pick['table']) : null,
                'message' => $pick['table']
                    ? 'You are on the waiting list for '.$pick['table']->label.'.'
                    : 'You are on the waiting list. We will notify you when a table frees up.',
            ];
        });
    }

    public function walkInAvailable(int $partySize = 1, ?CarbonInterface $now = null): bool
    {
        return $this->bestAvailableTable($partySize, $now) !== null;
    }

    public function bestAvailableTable(int $partySize, ?CarbonInterface $now = null): ?DiningTable
    {
        $now = CarbonImmutable::instance($now ?? now());
        $heldIds = $this->activelyHeldTableIds($now);

        return DiningTable::query()
            ->with(['floor', 'mergedTables'])
            ->where('is_active', true)
            ->whereNull('merged_into_table_id')
            ->where('status', TableStatus::Available)
            ->when($heldIds !== [], fn ($q) => $q->whereNotIn('id', $heldIds))
            ->get()
            ->filter(fn (DiningTable $t) => $t->effectiveCapacity() >= $partySize)
            // Smallest table that fits, then floor order, then label.
            ->sort(fn (DiningTable $a, DiningTable $b) => [
                $a->effectiveCapacity(),
                $a->floor?->sort_order ?? 9999,
                (string) $a->label,
            ] <=> [
                $b->effectiveCapacity(),
                $b->floor?->sort_order ?? 9999,
                (string) $b->label,
            ])
            ->first();
    }

    /**
     * FIFO reassignment for waiting entries; assign free tables under hold.
     */
    public function reassign(?CarbonInterface $now = null): int
    {
        $now = CarbonImmutable::instance($now ?? now());
        $changed = 0;

        return (int) DB::transaction(function () use ($now, &$changed) {
            $this->expireHolds($now);

            $waiting = QueueEntry::query()
                ->waiting()
                ->orderBy('created_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($waiting as $entry) {
                $free = $this->bestAvailableTable($entry->party_size, $now);
                if ($free) {
                    $this->assignTable($entry, $free, $now, soft: false);
                    $changed++;

                    continue;
                }

                $pick = $this->bestUpcomingTableForParty(
                    $entry->party_size,
                    $now,
                    ignoreEntryId: $entry->id,
                    forEntry: $entry,
                );
                $wait = $this->waitRangeForTable($pick['table'] ?? null, $now);
                $entry->forceFill([
                    'assigned_table_id' => $pick['table']?->id,
                    'estimated_wait_minutes_min' => $wait['min'],
                    'estimated_wait_minutes_max' => $wait['max'],
                ])->save();
                $this->broadcasts->queueUpdated($entry->fresh(['assignedTable.floor']));
            }

            return $changed;
        });
    }

    public function expireHolds(?CarbonInterface $now = null): int
    {
        $now = CarbonImmutable::instance($now ?? now());
        $expired = 0;

        $holds = QueueEntry::query()
            ->where('status', QueueEntryStatus::Assigned)
            ->whereNotNull('hold_expires_at')
            ->where('hold_expires_at', '<=', $now)
            ->lockForUpdate()
            ->get();

        foreach ($holds as $entry) {
            $entry->forceFill([
                'status' => QueueEntryStatus::NoShow,
                'hold_expires_at' => $entry->hold_expires_at,
            ])->save();
            $expired++;
        }

        return $expired;
    }

    public function assignTable(
        QueueEntry $entry,
        DiningTable $table,
        ?CarbonInterface $now = null,
        bool $soft = false,
    ): QueueEntry {
        $now = CarbonImmutable::instance($now ?? now());
        $minutes = $soft ? $this->softHoldMinutes() : $this->holdMinutes();

        $entry->forceFill([
            'status' => QueueEntryStatus::Assigned,
            'assigned_table_id' => $table->id,
            'assigned_at' => $now,
            'notified_at' => $now,
            'hold_expires_at' => $now->addMinutes($minutes),
            'estimated_wait_minutes_min' => 0,
            'estimated_wait_minutes_max' => 0,
        ])->save();

        $fresh = $entry->fresh(['assignedTable.floor']);
        $this->broadcasts->queueAssigned($fresh);
        $this->activity->record('queue.assigned', $fresh, [
            'assigned_table_id' => $table->id,
            'table_label' => $table->label,
            'soft_hold' => $soft,
        ]);

        return $fresh;
    }

    /**
     * Floor-manager walk-in with an explicit reserved table and time window.
     *
     * @return array{
     *   mode: 'reserved',
     *   entry: QueueEntry,
     *   walk_in_available: bool,
     *   suggested_table: array<string, mixed>,
     *   message: string
     * }
     */
    public function reserveWalkIn(
        Tenant $tenant,
        DiningTable $table,
        int $partySize,
        CarbonInterface $reservedFrom,
        CarbonInterface $reservedUntil,
        ?string $guestName = null,
        ?string $guestPhone = null,
    ): array {
        if ($partySize < 1) {
            throw ValidationException::withMessages([
                'party_size' => ['Party size must be at least 1.'],
            ]);
        }

        $from = CarbonImmutable::instance($reservedFrom);
        $until = CarbonImmutable::instance($reservedUntil);

        if ($until->lessThanOrEqualTo($from)) {
            throw ValidationException::withMessages([
                'reserved_until' => ['Reservation end must be after the start time.'],
            ]);
        }

        $entry = QueueEntry::query()->create([
            'tenant_id' => $tenant->id,
            'queue_token' => (string) Str::uuid(),
            'client_token' => null,
            'party_size' => $partySize,
            'guest_name' => $guestName,
            'guest_phone' => $guestPhone,
            'status' => QueueEntryStatus::Assigned,
            'assigned_table_id' => $table->id,
            'assigned_at' => $from,
            'notified_at' => now(),
            'hold_expires_at' => $until,
            'reserved_from' => $from,
            'reserved_until' => $until,
            'estimated_wait_minutes_min' => 0,
            'estimated_wait_minutes_max' => 0,
        ]);

        $loaded = $entry->load(['assignedTable.floor']);
        $this->broadcasts->queueAssigned($loaded);
        $this->activity->record('queue.reserved', $loaded, [
            'party_size' => $partySize,
            'assigned_table_id' => $table->id,
            'table_label' => $table->label,
            'reserved_from' => $from->toIso8601String(),
            'reserved_until' => $until->toIso8601String(),
        ]);

        return [
            'mode' => 'reserved',
            'entry' => $loaded,
            'walk_in_available' => true,
            'suggested_table' => $this->tablePayload($table),
            'message' => 'Table '.$table->label.' reserved through '.$until->toDayDateTimeString().'.',
        ];
    }

    public function cancel(QueueEntry $entry): QueueEntry
    {
        if (! $entry->status?->isActive()) {
            return $entry;
        }

        $entry->forceFill([
            'status' => QueueEntryStatus::Cancelled,
            'hold_expires_at' => null,
        ])->save();

        $this->activity->record('queue.cancelled', $entry, [
            'party_size' => $entry->party_size,
            'assigned_table_id' => $entry->assigned_table_id,
        ]);

        $this->broadcasts->queueUpdated($entry);
        $this->reassign();

        return $entry->fresh(['assignedTable.floor']);
    }

    public function markNoShow(QueueEntry $entry): QueueEntry
    {
        $entry->forceFill([
            'status' => QueueEntryStatus::NoShow,
            'hold_expires_at' => null,
        ])->save();

        $this->activity->record('queue.no_show', $entry, [
            'party_size' => $entry->party_size,
            'assigned_table_id' => $entry->assigned_table_id,
        ]);

        $this->broadcasts->queueUpdated($entry);
        $this->reassign();

        return $entry->fresh(['assignedTable.floor']);
    }

    public function seat(QueueEntry $entry, ?TableSession $session = null): QueueEntry
    {
        $entry->forceFill([
            'status' => QueueEntryStatus::Seated,
            'seated_at' => now(),
            'hold_expires_at' => null,
        ])->save();

        if ($session) {
            $session->forceFill([
                'queue_entry_id' => $entry->id,
            ])->save();

            if ($entry->party_size && $session->requiresPartySize()) {
                $session->forceFill([
                    'party_size' => $entry->party_size,
                    'party_size_confirmed_at' => now(),
                ])->save();
            }
        }

        $fresh = $entry->fresh(['assignedTable.floor']);
        $this->broadcasts->queueUpdated($fresh, ['action' => 'seated']);
        $this->activity->record('queue.seated', $fresh, [
            'party_size' => $entry->party_size,
            'assigned_table_id' => $entry->assigned_table_id,
            'table_session_id' => $session?->id,
        ]);

        return $fresh;
    }

    public function position(QueueEntry $entry): ?int
    {
        if ($entry->status !== QueueEntryStatus::Waiting) {
            return null;
        }

        return QueueEntry::query()
            ->waiting()
            ->where(function ($q) use ($entry) {
                $q->where('created_at', '<', $entry->created_at)
                    ->orWhere(function ($q2) use ($entry) {
                        $q2->where('created_at', $entry->created_at)
                            ->where('id', '<=', $entry->id);
                    });
            })
            ->count();
    }

    /**
     * Forecast rows for occupied tables.
     *
     * @param  string|list<string>|null  $floorId
     * @return list<array<string, mixed>>
     */
    public function forecast(?CarbonInterface $now = null, string|array|null $floorId = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());

        $tablesQuery = DiningTable::query()
            ->with(['floor', 'sessions' => fn ($q) => $q->active()->latest('opened_at')])
            ->where('is_active', true)
            ->whereIn('status', [TableStatus::Occupied, TableStatus::Cleaning, TableStatus::Reserved])
            ->orderBy('label');

        if ($floorId) {
            $tablesQuery->whereIn('floor_id', (array) $floorId);
        }

        $tables = $tablesQuery->get();

        $rows = [];
        foreach ($tables as $table) {
            /** @var TableSession|null $session */
            $session = $table->sessions->first();
            $freeAt = null;
            $basis = null;
            if ($session) {
                $estimate = $this->estimator->estimate($session, $now);
                $freeAt = $estimate['estimated_free_at'];
                $basis = $estimate['basis']->value;
            } elseif ($table->status === TableStatus::Cleaning) {
                $freeAt = $now->addMinutes($this->cleaningBufferMinutes());
                $basis = 'cleaning';
            }

            $rows[] = [
                'table' => $this->tablePayload($table),
                'status' => $table->status?->value,
                'estimated_free_at' => $freeAt,
                'estimate_basis' => $basis,
                'minutes_until_free' => $freeAt
                    ? max(0, (int) ceil($now->diffInMinutes($freeAt, false)))
                    : null,
            ];
        }

        return $rows;
    }

    /**
     * Choose upcoming busy table for a party with FIFO fairness.
     *
     * @return array{table: ?DiningTable, free_at: ?CarbonImmutable}
     */
    public function bestUpcomingTableForParty(
        int $partySize,
        ?CarbonInterface $now = null,
        ?string $ignoreEntryId = null,
        ?QueueEntry $forEntry = null,
    ): array {
        $now = CarbonImmutable::instance($now ?? now());
        $candidates = $this->candidateBusyTables($partySize, $now);

        if ($candidates->isEmpty()) {
            return ['table' => null, 'free_at' => null];
        }

        // Older waiting parties reserve their best-fit table when this party would steal it.
        $reservedIds = $this->fifoReservedTableIds($partySize, $now, $ignoreEntryId, $forEntry);
        $candidates = $candidates->reject(fn (array $row) => in_array($row['table']->id, $reservedIds, true));

        if ($candidates->isEmpty()) {
            // Fall back: still show something, but prefer tables the older party cannot use.
            $candidates = $this->candidateBusyTables($partySize, $now);
        }

        $best = $candidates->sort(function (array $a, array $b) use ($partySize) {
            $cmp = $a['free_at']->timestamp <=> $b['free_at']->timestamp;
            if ($cmp !== 0) {
                return $cmp;
            }
            $wasteA = $a['table']->effectiveCapacity() - $partySize;
            $wasteB = $b['table']->effectiveCapacity() - $partySize;
            if ($wasteA !== $wasteB) {
                return $wasteA <=> $wasteB;
            }

            return strcmp((string) $a['table']->label, (string) $b['table']->label);
        })->first();

        return [
            'table' => $best['table'] ?? null,
            'free_at' => $best['free_at'] ?? null,
        ];
    }

    /**
     * @return Collection<int, array{table: DiningTable, free_at: CarbonImmutable}>
     */
    protected function candidateBusyTables(int $partySize, CarbonImmutable $now): Collection
    {
        $heldIds = $this->activelyHeldTableIds($now);

        $tables = DiningTable::query()
            ->with(['floor', 'mergedTables', 'sessions' => fn ($q) => $q->active()->latest('opened_at')])
            ->where('is_active', true)
            ->whereNull('merged_into_table_id')
            ->where('status', '!=', TableStatus::OutOfService)
            ->where(function ($q) {
                $q->whereIn('status', [
                    TableStatus::Occupied,
                    TableStatus::Cleaning,
                    TableStatus::Reserved,
                ])->orWhere('status', TableStatus::Available);
            })
            ->get()
            ->filter(function (DiningTable $table) use ($heldIds, $partySize) {
                if ($table->effectiveCapacity() < $partySize) {
                    return false;
                }
                // Soft/assignment holds and free tables are not "upcoming" candidates.
                if (in_array($table->id, $heldIds, true)) {
                    return false;
                }

                return $table->status !== TableStatus::Available;
            });

        return $tables->map(function (DiningTable $table) use ($now) {
            return [
                'table' => $table,
                'free_at' => $this->tableFreeAt($table, $now),
            ];
        })->values();
    }

    /**
     * Tables reserved by earlier waiting parties that this party must not jump.
     *
     * @return list<string>
     */
    protected function fifoReservedTableIds(
        int $partySize,
        CarbonImmutable $now,
        ?string $ignoreEntryId,
        ?QueueEntry $forEntry,
    ): array {
        $older = QueueEntry::query()
            ->waiting()
            ->when($forEntry, fn ($q) => $q->where(function ($q2) use ($forEntry) {
                $q2->where('created_at', '<', $forEntry->created_at)
                    ->orWhere(function ($q3) use ($forEntry) {
                        $q3->where('created_at', $forEntry->created_at)
                            ->where('id', '<', $forEntry->id);
                    });
            }))
            ->when($ignoreEntryId && ! $forEntry, fn ($q) => $q->whereKeyNot($ignoreEntryId))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $reserved = [];
        foreach ($older as $entry) {
            $pick = $this->candidateBusyTables($entry->party_size, $now)
                ->reject(fn (array $row) => in_array($row['table']->id, $reserved, true))
                ->sort(function (array $a, array $b) use ($entry) {
                    $cmp = $a['free_at']->timestamp <=> $b['free_at']->timestamp;
                    if ($cmp !== 0) {
                        return $cmp;
                    }
                    $wasteA = $a['table']->effectiveCapacity() - $entry->party_size;
                    $wasteB = $b['table']->effectiveCapacity() - $entry->party_size;
                    if ($wasteA !== $wasteB) {
                        return $wasteA <=> $wasteB;
                    }

                    return strcmp((string) $a['table']->label, (string) $b['table']->label);
                })
                ->first();

            if ($pick && $pick['table']->effectiveCapacity() >= $entry->party_size) {
                // Only reserve if the older party can use this table and a jumper would steal it.
                if ($pick['table']->effectiveCapacity() < $partySize) {
                    continue;
                }
                $reserved[] = $pick['table']->id;
            }
        }

        return $reserved;
    }

    protected function tableFreeAt(DiningTable $table, CarbonImmutable $now): CarbonImmutable
    {
        if ($table->status === TableStatus::Cleaning) {
            return $now->addMinutes($this->cleaningBufferMinutes());
        }

        /** @var TableSession|null $session */
        $session = $table->sessions->first();
        if ($session) {
            $estimate = $this->estimator->estimate($session, $now);
            $freeAt = $estimate['estimated_free_at']->addMinutes($this->cleaningBufferMinutes());

            return $freeAt->gt($now) ? $freeAt : $now->addMinutes($this->cleaningBufferMinutes());
        }

        return $now->addMinutes($this->estimator->prepMidpoint() + $this->estimator->dineMidpoint() + $this->cleaningBufferMinutes());
    }

    /**
     * @return array{min: int, max: int}
     */
    public function waitRangeForTable(?DiningTable $table, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        if (! $table) {
            $min = $this->estimator->prepMin() + $this->estimator->dineMin() + $this->cleaningBufferMinutes();
            $max = $this->estimator->prepMax() + $this->estimator->dineMax() + $this->cleaningBufferMinutes();

            return ['min' => $min, 'max' => $max];
        }

        $table->loadMissing(['sessions' => fn ($q) => $q->active()->latest('opened_at')]);
        /** @var TableSession|null $session */
        $session = $table->sessions->first();

        if ($session) {
            $range = $this->estimator->estimateRange($session, $now);
            $buffer = $this->cleaningBufferMinutes();

            return [
                'min' => max(0, $range['earliest'] + $buffer),
                'max' => max(0, $range['latest'] + $buffer),
            ];
        }

        if ($table->status === TableStatus::Cleaning) {
            $b = $this->cleaningBufferMinutes();

            return ['min' => $b, 'max' => $b];
        }

        $min = $this->estimator->prepMin() + $this->estimator->dineMin() + $this->cleaningBufferMinutes();
        $max = $this->estimator->prepMax() + $this->estimator->dineMax() + $this->cleaningBufferMinutes();

        return ['min' => $min, 'max' => $max];
    }

    /**
     * @return list<string>
     */
    protected function activelyHeldTableIds(CarbonImmutable $now): array
    {
        return QueueEntry::query()
            ->where('status', QueueEntryStatus::Assigned)
            ->whereNotNull('assigned_table_id')
            ->where(function ($q) use ($now) {
                $q->whereNull('hold_expires_at')
                    ->orWhere('hold_expires_at', '>', $now);
            })
            ->pluck('assigned_table_id')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array{
     *   mode: 'walk_in'|'queued',
     *   entry: QueueEntry,
     *   walk_in_available: bool,
     *   suggested_table: ?array<string, mixed>,
     *   message: string
     * }
     */
    protected function joinResult(QueueEntry $entry, CarbonImmutable $now): array
    {
        $entry->load(['assignedTable.floor']);
        $isWalkIn = $entry->status === QueueEntryStatus::Assigned
            && ($entry->estimated_wait_minutes_max ?? 0) === 0;

        return [
            'mode' => $isWalkIn ? 'walk_in' : 'queued',
            'entry' => $entry,
            'walk_in_available' => $isWalkIn,
            'suggested_table' => $entry->assignedTable ? $this->tablePayload($entry->assignedTable) : null,
            'message' => 'You already have an active waiting list entry.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function tablePayload(DiningTable $table): array
    {
        $table->loadMissing(['floor', 'mergedTables']);

        return [
            'id' => $table->id,
            'label' => $table->label,
            'code' => $table->code,
            'capacity' => $table->effectiveCapacity(),
            'status' => $table->status?->value,
            'floor' => $table->floor ? [
                'id' => $table->floor->id,
                'name' => $table->floor->name,
                'sort_order' => $table->floor->sort_order,
            ] : null,
        ];
    }

    public function softHoldMinutes(): int
    {
        return (int) config('restora.queue.soft_hold_minutes', 3);
    }

    public function holdMinutes(): int
    {
        return (int) config('restora.queue.hold_minutes', 10);
    }

    public function cleaningBufferMinutes(): int
    {
        return (int) config('restora.queue.cleaning_buffer_minutes', 5);
    }
}
