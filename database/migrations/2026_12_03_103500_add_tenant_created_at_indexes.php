<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ensure tenant-scoped tables have (tenant_id, created_at) or an equivalent
     * useful composite for status / activity queries.
     */
    public function up(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->index(['tenant_id', 'created_at'], 'dining_tables_tenant_id_created_at_index');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->index(['tenant_id', 'created_at'], 'order_items_tenant_id_created_at_index');
        });

        Schema::table('order_status_events', function (Blueprint $table) {
            $table->index(['tenant_id', 'happened_at'], 'order_status_events_tenant_id_happened_at_index');
        });

        Schema::table('order_payments', function (Blueprint $table) {
            $table->index(['tenant_id', 'created_at'], 'order_payments_tenant_id_created_at_index');
        });

        Schema::table('game_sessions', function (Blueprint $table) {
            $table->index(['tenant_id', 'status', 'created_at'], 'game_sessions_tenant_id_status_created_at_index');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->index(['tenant_id', 'created_at'], 'users_tenant_id_created_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->dropIndex('dining_tables_tenant_id_created_at_index');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropIndex('order_items_tenant_id_created_at_index');
        });

        Schema::table('order_status_events', function (Blueprint $table) {
            $table->dropIndex('order_status_events_tenant_id_happened_at_index');
        });

        Schema::table('order_payments', function (Blueprint $table) {
            $table->dropIndex('order_payments_tenant_id_created_at_index');
        });

        Schema::table('game_sessions', function (Blueprint $table) {
            $table->dropIndex('game_sessions_tenant_id_status_created_at_index');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('users_tenant_id_created_at_index');
        });
    }
};
