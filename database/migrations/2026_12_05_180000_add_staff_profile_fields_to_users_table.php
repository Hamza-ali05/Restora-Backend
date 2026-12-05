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
            $table->string('address')->nullable()->after('mobile_number');
            $table->string('other_mobile_number', 30)->nullable()->after('address');
            $table->string('cnic_number', 15)->nullable()->after('other_mobile_number');
            $table->string('cnic_picture')->nullable()->after('cnic_number');
        });

        // Roster staff may omit email; keep uniqueness for non-null values.
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE users ALTER COLUMN email DROP NOT NULL');
        } else {
            Schema::table('users', function (Blueprint $table) {
                $table->string('email')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement("UPDATE users SET email = CONCAT('missing-', id, '@roster.local') WHERE email IS NULL");
            DB::statement('ALTER TABLE users ALTER COLUMN email SET NOT NULL');
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'address',
                'other_mobile_number',
                'cnic_number',
                'cnic_picture',
            ]);
        });
    }
};
