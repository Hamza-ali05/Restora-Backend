<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('confirmed_at')->nullable()->after('estimated_minutes');
            $table->foreignUuid('confirmed_by')->nullable()->after('confirmed_at')->constrained('users')->nullOnDelete();
            $table->string('rejection_reason_code')->nullable()->after('cancelled_at');
            $table->text('rejection_note')->nullable()->after('rejection_reason_code');
        });

        DB::table('orders')->orderBy('id')->chunkById(100, function ($rows): void {
            foreach ($rows as $row) {
                DB::table('orders')->where('id', $row->id)->update([
                    'confirmed_at' => $row->accepted_at,
                    'confirmed_by' => $row->accepted_by,
                ]);
            }
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['accepted_by']);
            $table->dropColumn(['accepted_at', 'accepted_by']);
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->decimal('tax_rate_percent', 5, 2)->nullable()->after('is_active');
        });

        Schema::table('order_status_events', function (Blueprint $table) {
            $table->string('type')->default('status_change')->after('order_id');
        });
    }

    public function down(): void
    {
        Schema::table('order_status_events', function (Blueprint $table) {
            $table->dropColumn('type');
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('tax_rate_percent');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('accepted_at')->nullable()->after('estimated_minutes');
            $table->foreignUuid('accepted_by')->nullable()->after('accepted_at')->constrained('users')->nullOnDelete();
        });

        DB::table('orders')->orderBy('id')->chunkById(100, function ($rows): void {
            foreach ($rows as $row) {
                DB::table('orders')->where('id', $row->id)->update([
                    'accepted_at' => $row->confirmed_at,
                    'accepted_by' => $row->confirmed_by,
                ]);
            }
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['confirmed_by']);
            $table->dropColumn(['confirmed_at', 'confirmed_by', 'rejection_reason_code', 'rejection_note']);
        });
    }
};
