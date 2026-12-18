<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_addons', function (Blueprint $table) {
            $table->string('image_path')->nullable()->after('price');
        });

        Schema::table('menu_deals', function (Blueprint $table) {
            $table->string('image_path')->nullable()->after('price');
        });
    }

    public function down(): void
    {
        Schema::table('menu_addons', function (Blueprint $table) {
            $table->dropColumn('image_path');
        });

        Schema::table('menu_deals', function (Blueprint $table) {
            $table->dropColumn('image_path');
        });
    }
};
