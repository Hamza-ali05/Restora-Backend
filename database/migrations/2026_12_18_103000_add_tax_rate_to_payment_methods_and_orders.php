<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_payment_methods', function (Blueprint $table) {
            $table->decimal('tax_rate_percent', 5, 2)->default(0)->after('icon');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('tax_rate_percent', 5, 2)->nullable()->after('tax');
        });

        $default = (float) config('restora.orders.tax_rate_percent', 5);
        foreach (DB::table('tenants')->select('id', 'tax_rate_percent')->get() as $tenant) {
            DB::table('tenant_payment_methods')
                ->where('tenant_id', $tenant->id)
                ->update(['tax_rate_percent' => $tenant->tax_rate_percent ?? $default]);
        }
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('tax_rate_percent'));
        Schema::table('tenant_payment_methods', fn (Blueprint $table) => $table->dropColumn('tax_rate_percent'));
    }
};
