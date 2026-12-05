<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->uuid('restaurant_qr_token')->nullable()->unique()->after('is_active');
        });

        $tenants = DB::table('tenants')->select('id')->whereNull('restaurant_qr_token')->get();
        foreach ($tenants as $tenant) {
            DB::table('tenants')->where('id', $tenant->id)->update([
                'restaurant_qr_token' => (string) Str::uuid(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropUnique(['restaurant_qr_token']);
            $table->dropColumn('restaurant_qr_token');
        });
    }
};
