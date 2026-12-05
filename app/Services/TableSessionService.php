<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\SessionCloseReason;
use App\Enums\SessionStatus;
use App\Events\SessionEstimateChanged;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\TableSession;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TableSessionService
{
    public function __construct(
        protected TableStatusService $tableStatuses,
        protected TurnaroundEstimator $estimator,
    ) {}

    public function openOrReuse(DiningTable $table, ?string $guestToken = null): TableSession
    {
        return DB::transaction(function () use ($table, $guestToken) {
            /** @var DiningTable $lockedTable */
            $lockedTable = DiningTable::query()
                ->whereKey($table->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (is_string($guestToken) && $guestToken !== '') {
                $byToken = TableSession::query()
                    ->where('guest_token', $guestToken)
                    ->where('dining_table_id', $lockedTable->id)
                    ->active()
                    ->lockForUpdate()
                    ->first();

                if ($byToken) {
                    return $byToken->load('diningTable');
                }
            }

            $existing = TableSession::query()
                ->where('dining_table_id', $lockedTable->id)
                ->active()
                ->orderBy('opened_at')
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return $existing->load('diningTable');
            }

            $session = TableSession::query()->create([
                'tenant_id' => $lockedTable->tenant_id,
                'dining_table_id' => $lockedTable->id,
                'guest_token' => (string) Str::uuid(),
                'status' => SessionStatus::Open,
                'opened_at' => now(),
                'seated_at' => now(),
            ]);

            $this->estimator->apply($session);
            $this->tableStatuses->markOccupied($lockedTable);

            return $session->fresh(['diningTable']);
        });
    }

    public function confirmPartySize(TableSession $session, int $partySize): TableSession
    {
        $session->loadMissing('diningTable');
        $table = $session->diningTable;
        abort_unless($table, 404);

        $table->loadMissing('mergedTables');
        $capacity = $table->effectiveCapacity();
        $maxOver = (int) config('restora.sessions.max_party_over_capacity', 4);
        $maxAllowed = $capacity + $maxOver;

        if ($partySize < 1) {
            throw ValidationException::withMessages([
                'party_size' => ['Party size must be at least 1.'],
            ]);
        }

        if ($partySize > $maxAllowed) {
            $message = "Party size cannot exceed {$maxAllowed} for this table (capacity {$capacity} + {$maxOver}). Ask a manager for help.";
            throw new HttpResponseException(response()->json([
                'message' => $message,
                'errors' => [
                    'party_size' => [$message],
                ],
                'suggest_manager_help' => true,
            ], 422));
        }

        $session->forceFill([
            'party_size' => $partySize,
            'party_size_confirmed_at' => now(),
        ])->save();

        return $session->fresh(['diningTable']);
    }

    public function assertPartySizeConfirmed(TableSession $session): void
    {
        if ($session->requiresPartySize()) {
            $message = 'Confirm how many guests are at the table before ordering.';
            throw new HttpResponseException(response()->json([
                'message' => $message,
                'code' => 'party_size_required',
                'errors' => [
                    'party_size' => [$message],
                ],
            ], 422));
        }
    }

    public function syncFromOrder(Order $order, string $event): TableSession
    {
        $session = $order->tableSession ?? TableSession::query()->findOrFail($order->table_session_id);

        return DB::transaction(function () use ($session, $order, $event) {
            /** @var TableSession $locked */
            $locked = TableSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($event === 'placed') {
                if (! $locked->first_order_at) {
                    $locked->first_order_at = now();
                }
                if ($locked->status === SessionStatus::Open) {
                    $locked->status = SessionStatus::Ordering;
                }
            }

            if (in_array($event, ['accepted', 'preparing', 'ready'], true)) {
                if (! $locked->first_order_at) {
                    $locked->first_order_at = $order->confirmed_at ?? now();
                }
                if (in_array($locked->status, [SessionStatus::Open, SessionStatus::Ordering], true)) {
                    $locked->status = SessionStatus::Preparing;
                }
            }

            if ($event === 'delivered') {
                $isFirstDelivered = ! $locked->food_delivered_at
                    && $this->isFirstNonCancelledOrder($locked, $order);

                if ($isFirstDelivered) {
                    $locked->food_delivered_at = $order->delivered_at ?? now();
                    $locked->status = SessionStatus::Dining;
                } elseif ($locked->status !== SessionStatus::Closed) {
                    $locked->status = SessionStatus::Dining;
                }
            }

            $locked->save();

            if (in_array($event, ['placed', 'accepted', 'ready', 'delivered'], true)) {
                $this->estimator->apply($locked);
                SessionEstimateChanged::dispatch($locked->fresh());
            }

            return $locked->fresh(['diningTable']);
        });
    }

    public function close(
        TableSession $session,
        SessionCloseReason $reason,
        ?User $actor = null,
    ): TableSession {
        return DB::transaction(function () use ($session, $reason, $actor) {
            /** @var TableSession $locked */
            $locked = TableSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === SessionStatus::Closed) {
                return $locked->load('diningTable');
            }

            $locked->forceFill([
                'status' => SessionStatus::Closed,
                'closed_at' => now(),
                'close_reason' => $reason,
                'closed_by_user_id' => $actor?->id,
            ])->save();

            if ($locked->dining_table_id) {
                $table = DiningTable::query()->whereKey($locked->dining_table_id)->first();
                if ($table) {
                    $this->tableStatuses->markCleaning($table);
                }
            }

            return $locked->fresh(['diningTable']);
        });
    }

    protected function isFirstNonCancelledOrder(TableSession $session, Order $order): bool
    {
        $firstId = Order::query()
            ->where('table_session_id', $session->id)
            ->where('status', '!=', OrderStatus::Cancelled)
            ->orderBy('created_at')
            ->orderBy('id')
            ->value('id');

        return $firstId === $order->id;
    }
}
