<?php

namespace App\Enums;

enum NotificationType: string
{
    case NewOrderPending = 'new_order_pending';
    case SlaBreached = 'sla_breached';
    case SlaEscalated = 'sla_escalated';
    case OrderReady = 'order_ready';
    case ComplaintCreated = 'complaint_created';
    case LowStock = 'low_stock';
    case OrderModified = 'order_modified';
    case TableFree = 'table_free';
    case Activity = 'activity';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
