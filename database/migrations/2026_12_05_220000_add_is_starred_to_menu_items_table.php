<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            $table->boolean('is_starred')->default(false)->after('is_specialty');
            $table->index(['tenant_id', 'is_starred']);
        });
    }

    public function down(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'is_starred']);
            $table->dropColumn('is_starred');
        });
    }
};
