<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Floor managers may be responsible for several floors.
            $table->json('floor_ids')->nullable()->after('floor_id');
            // CNIC is captured as separate front and back images.
            $table->string('cnic_back_picture')->nullable()->after('cnic_picture');
        });

        DB::table('users')
            ->whereNotNull('floor_id')
            ->orderBy('id')
            ->each(function (object $user): void {
                DB::table('users')
                    ->where('id', $user->id)
                    ->update(['floor_ids' => json_encode([$user->floor_id])]);
            });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['floor_ids', 'cnic_back_picture']);
        });
    }
};
