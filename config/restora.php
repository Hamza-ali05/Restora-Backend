<?php

return [
    'sessions' => [
        'max_party_over_capacity' => (int) env('RESTORA_MAX_PARTY_OVER_CAPACITY', 4),
        'idle_expire_hours_after_delivery' => (float) env('RESTORA_SESSION_EXPIRE_HOURS', 4),
    ],

    'turnaround' => [
        'prep_min' => (int) env('RESTORA_PREP_MIN', 30),
        'prep_max' => (int) env('RESTORA_PREP_MAX', 40),
        'dine_min' => (int) env('RESTORA_DINE_MIN', 30),
        'dine_max' => (int) env('RESTORA_DINE_MAX', 40),
        'overdue_grace_minutes' => (int) env('RESTORA_OVERDUE_GRACE_MINUTES', 10),
    ],

    'queue' => [
        'soft_hold_minutes' => (int) env('RESTORA_QUEUE_SOFT_HOLD_MINUTES', 3),
        'hold_minutes' => (int) env('RESTORA_QUEUE_HOLD_MINUTES', 10),
        'cleaning_buffer_minutes' => (int) env('RESTORA_QUEUE_CLEANING_BUFFER_MINUTES', 5),
        'allow_table_merge' => (bool) env('RESTORA_QUEUE_ALLOW_TABLE_MERGE', false),
        'allow_any_free_table_on_scan' => (bool) env('RESTORA_QUEUE_ALLOW_ANY_FREE_ON_SCAN', true),
        'join_per_minute' => (int) env('RESTORA_QUEUE_JOIN_PER_MINUTE', 10),
    ],

    'orders' => [
        'tax_rate_percent' => (float) env('RESTORA_TAX_RATE_PERCENT', 5),
        'complaint_per_minute' => (int) env('RESTORA_COMPLAINT_PER_MINUTE', 5),
        'kitchen_sla_minutes' => (int) env('RESTORA_KITCHEN_SLA_MINUTES', 10),
        'kitchen_sla_escalation_minutes' => (int) env('RESTORA_KITCHEN_SLA_ESCALATION_MINUTES', 5),
    ],

    'inventory' => [
        'deduction_mode' => env('RESTORA_INVENTORY_DEDUCTION_MODE', 'on_preparing'),
    ],

    'activity' => [
        'retention_days' => (int) env('RESTORA_ACTIVITY_RETENTION_DAYS', 180),
        'security_retention_days' => (int) env('RESTORA_ACTIVITY_SECURITY_RETENTION_DAYS', 365),
    ],
];
