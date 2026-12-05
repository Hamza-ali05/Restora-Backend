<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('table_sessions', function (Blueprint $table) {
            $table->unsignedTinyInteger('party_size')->nullable()->after('guest_phone');
            $table->timestamp('party_size_confirmed_at')->nullable()->after('party_size');
            $table->timestamp('seated_at')->nullable()->after('opened_at');
            $table->timestamp('first_order_at')->nullable()->after('seated_at');
            $table->timestamp('food_delivered_at')->nullable()->after('first_order_at');
            $table->timestamp('estimated_free_at')->nullable()->after('closed_at');
            $table->string('estimate_basis')->nullable()->after('estimated_free_at');
            $table->string('close_reason')->nullable()->after('estimate_basis');
            $table->foreignUuid('closed_by_user_id')
                ->nullable()
                ->after('close_reason')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('table_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('closed_by_user_id');
            $table->dropColumn([
                'party_size',
                'party_size_confirmed_at',
                'seated_at',
                'first_order_at',
                'food_delivered_at',
                'estimated_free_at',
                'estimate_basis',
                'close_reason',
            ]);
        });
    }
};
