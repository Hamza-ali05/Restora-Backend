<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // NULL = unlimited tables.
        Schema::table('tenants', function (Blueprint $table) {
            $table->unsignedInteger('max_tables')->nullable()->after('owner_cnic');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn('max_tables'));
    }
};
