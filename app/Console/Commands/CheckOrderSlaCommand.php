<?php

namespace App\Console\Commands;

use App\Contracts\ActivityRecorder;
use App\Enums\NotificationSeverity;
use App\Enums\NotificationType;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\BroadcastDispatcher;
use App\Services\NotificationService;
use App\Services\OrderWorkflow;
use App\Support\KitchenSla;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CheckOrderSlaCommand extends Command
{
    protected $signature = 'orders:check-sla';

    protected $description = 'Mark kitchen SLA breaches and escalate untouched accepted orders';

    public function handle(
        NotificationService $notifications,
        OrderWorkflow $workflow,
        ActivityRecorder $activity,
        BroadcastDispatcher $broadcasts,
    ): int {
        $breached = 0;
        $escalated = 0;
        $escalationMinutes = KitchenSla::escalationMinutes();

        Tenant::query()->orderBy('id')->each(function (Tenant $tenant) use (
            $notifications,
            $workflow,
            $activity,
            $broadcasts,
            $escalationMinutes,
            &$breached,
            &$escalated,
        ) {
            TenantContext::run($tenant, function () use (
                $tenant,
                $notifications,
                $workflow,
                $activity,
                $broadcasts,
                $escalationMinutes,
                &$breached,
                &$escalated,
            ) {
                DB::transaction(function () use (
                    $tenant,
                    $notifications,
                    $workflow,
                    $activity,
                    $broadcasts,
                    $escalationMinutes,
                    &$breached,
                    &$escalated,
                ) {
                    $now = now();

                    $candidates = Order::query()
                        ->where('status', OrderStatus::Accepted->value)
                        ->whereNull('kitchen_started_at')
                        ->whereNotNull('sla_due_at')
                        ->where('sla_due_at', '<=', $now)
                        ->where('sla_escalation_level', '<', 2)
                        ->lockForUpdate()
                        ->get();

                    foreach ($candidates as $order) {
                        $level = (int) $order->sla_escalation_level;

                        if ($level < 1) {
                            $order->forceFill([
                                'sla_breached_at' => $order->sla_breached_at ?? $now,
                                'sla_escalation_level' => 1,
                            ])->save();

                            $workflow->recordEvent(
                                $order,
                                $order->status,
                                $order->status,
                                null,
                                ['sla_due_at' => $order->sla_due_at?->toIso8601String()],
                                'sla_breached',
                                'Kitchen SLA breached',
                            );

                            $notifications->notifyRole(
                                $tenant->id,
                                [UserRole::Manager, UserRole::Admin, UserRole::SuperAdmin],
                                NotificationType::SlaBreached,
                                'Kitchen SLA breached',
                                'Order '.$order->order_number.' has not started preparing.',
                                NotificationSeverity::Critical,
                                ['order_number' => $order->order_number, 'level' => 1],
                                'sla_breached:'.$order->id.':L1',
                                $order->id,
                                $order->dining_table_id,
                            );

                            $activity->record('order.sla_breached', $order, [
                                'level' => 1,
                                'sla_due_at' => $order->sla_due_at?->toIso8601String(),
                            ]);

                            $broadcasts->slaBreached($order, 1);

                            $breached++;
                            $level = 1;
                        }

                        $escalateAt = $order->sla_due_at?->copy()->addMinutes($escalationMinutes);
                        if ($level < 2 && $escalateAt !== null && $now->greaterThanOrEqualTo($escalateAt)) {
                            $order->forceFill([
                                'sla_escalation_level' => 2,
                                'sla_breached_at' => $order->sla_breached_at ?? $now,
                            ])->save();

                            $workflow->recordEvent(
                                $order,
                                $order->status,
                                $order->status,
                                null,
                                ['escalation_level' => 2],
                                'sla_escalated',
                                'Kitchen SLA escalated',
                            );

                            $notifications->notifyRole(
                                $tenant->id,
                                [UserRole::Manager, UserRole::Admin, UserRole::SuperAdmin],
                                NotificationType::SlaEscalated,
                                'Kitchen SLA escalated',
                                'Order '.$order->order_number.' still waiting for kitchen.',
                                NotificationSeverity::Critical,
                                ['order_number' => $order->order_number, 'level' => 2],
                                'sla_escalated:'.$order->id.':L2',
                                $order->id,
                                $order->dining_table_id,
                            );

                            $activity->record('order.sla_escalated', $order, [
                                'level' => 2,
                            ]);

                            $broadcasts->slaBreached($order, 2, ['escalated' => true]);

                            $escalated++;
                        }
                    }
                });
            });
        });

        $this->info("Breached {$breached}; escalated {$escalated}.");

        return self::SUCCESS;
    }
}
