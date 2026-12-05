<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('signed_agreement_path')->nullable()->after('logo');
            $table->timestamp('signed_agreement_uploaded_at')->nullable()->after('signed_agreement_path');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['signed_agreement_path', 'signed_agreement_uploaded_at']);
        });
    }
};
