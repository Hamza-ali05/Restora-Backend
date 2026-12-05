<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('inventory_deduction_mode', 32)
                ->default('on_preparing')
                ->after('auto_disable_menu_items');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->boolean('usage_logged')->default(false)->after('notes');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignUuid('reverses_movement_id')
                ->nullable()
                ->after('idempotency_key')
                ->constrained('stock_movements')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reverses_movement_id');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('usage_logged');
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('inventory_deduction_mode');
        });
    }
};
