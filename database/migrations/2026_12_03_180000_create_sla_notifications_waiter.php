<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->unsignedSmallInteger('kitchen_sla_minutes')->default(10)->after('inventory_deduction_mode');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('sla_due_at')->nullable()->after('confirmed_at');
            $table->timestamp('kitchen_started_at')->nullable()->after('preparing_at');
            $table->timestamp('sla_breached_at')->nullable()->after('kitchen_started_at');
            $table->unsignedTinyInteger('sla_escalation_level')->default(0)->after('sla_breached_at');
            $table->foreignUuid('assigned_waiter_id')->nullable()->after('delivered_by')->constrained('users')->nullOnDelete();

            $table->index(['tenant_id', 'status', 'sla_due_at']);
        });

        Schema::create('app_notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('role', 64)->nullable();
            $table->string('type', 64);
            $table->string('title');
            $table->text('body')->nullable();
            $table->string('severity', 32)->default('info');
            $table->json('data')->nullable();
            $table->foreignUuid('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignUuid('table_id')->nullable()->constrained('dining_tables')->nullOnDelete();
            $table->string('dedupe_key')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['tenant_id', 'dedupe_key']);
            $table->index(['tenant_id', 'user_id', 'read_at']);
            $table->index(['tenant_id', 'role', 'read_at']);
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

    public function down(): void
    {
        Schema::dropIfExists('waiter_calls');
        Schema::dropIfExists('app_notifications');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assigned_waiter_id');
            $table->dropColumn([
                'sla_due_at',
                'kitchen_started_at',
                'sla_breached_at',
                'sla_escalation_level',
            ]);
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('kitchen_sla_minutes');
        });
    }
};
