<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('address_line_1')->nullable()->after('email');
            $table->string('address_line_2')->nullable()->after('address_line_1');
            $table->string('contact_person_name')->nullable()->after('address_line_2');
            $table->string('owner_name')->nullable()->after('contact_person_name');
            $table->string('owner_cnic', 15)->nullable()->after('owner_name');
        });

        if (Schema::hasColumn('tenants', 'location')) {
            DB::table('tenants')->orderBy('id')->chunkById(100, function ($rows) {
                foreach ($rows as $row) {
                    DB::table('tenants')
                        ->where('id', $row->id)
                        ->update([
                            'address_line_1' => $row->location,
                        ]);
                }
            });

            Schema::table('tenants', function (Blueprint $table) {
                $table->dropColumn('location');
            });
        }
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('location')->nullable()->after('email');
        });

        DB::table('tenants')->orderBy('id')->chunkById(100, function ($rows) {
            foreach ($rows as $row) {
                DB::table('tenants')
                    ->where('id', $row->id)
                    ->update([
                        'location' => $row->address_line_1,
                    ]);
            }
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn([
                'address_line_1',
                'address_line_2',
                'contact_person_name',
                'owner_name',
                'owner_cnic',
            ]);
        });
    }
};
