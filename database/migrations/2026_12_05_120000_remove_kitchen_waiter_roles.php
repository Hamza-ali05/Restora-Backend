<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')
            ->whereIn('role', ['kitchen', 'waiter'])
            ->update(['role' => 'manager']);

        if (Schema::hasTable('waiter_calls')) {
            Schema::drop('waiter_calls');
        }

        if (Schema::hasColumn('orders', 'assigned_waiter_id')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropConstrainedForeignId('assigned_waiter_id');
            });
        }
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'assigned_waiter_id')) {
                $table->foreignUuid('assigned_waiter_id')->nullable()->after('delivered_by')->constrained('users')->nullOnDelete();
            }
        });

        Schema::create('waiter_calls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignUuid('dining_table_id')->constrained('dining_tables')->cascadeOnDelete();
            $table->foreignUuid('called_by')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('waiter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 32);
            $table->string('status', 32)->default('open');
            $table->string('note')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'created_at']);
            $table->index(['tenant_id', 'dining_table_id', 'reason', 'created_at']);
        });
    }
};