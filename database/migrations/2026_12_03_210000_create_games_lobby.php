<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->boolean('games_enabled')->default(true)->after('restaurant_qr_token');
            $table->boolean('show_table_label_in_games')->default(false)->after('games_enabled');
        });

        Schema::table('table_sessions', function (Blueprint $table) {
            $table->boolean('open_to_play')->default(false)->after('closed_by_user_id');
            $table->string('game_nickname', 40)->nullable()->after('open_to_play');
            $table->timestamp('game_presence_at')->nullable()->after('game_nickname');
        });

        Schema::create('games', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('game_type', 20);
            $table->string('status', 20)->default('lobby');
            $table->foreignUuid('host_table_session_id')->constrained('table_sessions')->cascadeOnDelete();
            $table->unsignedTinyInteger('max_players')->default(2);
            $table->string('scope', 20)->default('same_table');
            $table->json('state')->nullable();
            $table->unsignedInteger('version')->default(0);
            $table->uuid('turn_player_id')->nullable();
            $table->uuid('winner_player_id')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'status', 'updated_at']);
        });

        Schema::create('game_players', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('game_id')->constrained('games')->cascadeOnDelete();
            $table->foreignUuid('table_session_id')->constrained('table_sessions')->cascadeOnDelete();
            $table->string('display_name', 40);
            $table->string('seat', 20);
            $table->boolean('is_ready')->default(false);
            $table->boolean('is_connected')->default(true);
            $table->timestamp('joined_at');
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['game_id', 'table_session_id']);
            $table->index(['game_id', 'seat']);
        });

        Schema::table('games', function (Blueprint $table) {
            $table->foreign('turn_player_id')->references('id')->on('game_players')->nullOnDelete();
            $table->foreign('winner_player_id')->references('id')->on('game_players')->nullOnDelete();
        });

        Schema::create('game_invites', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('game_id')->constrained('games')->cascadeOnDelete();
            $table->foreignUuid('from_table_session_id')->constrained('table_sessions')->cascadeOnDelete();
            $table->foreignUuid('to_table_session_id')->nullable()->constrained('table_sessions')->nullOnDelete();
            $table->string('status', 20)->default('pending');
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['game_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_invites');

        Schema::table('games', function (Blueprint $table) {
            $table->dropForeign(['turn_player_id']);
            $table->dropForeign(['winner_player_id']);
        });

        Schema::dropIfExists('game_players');
        Schema::dropIfExists('games');

        Schema::table('table_sessions', function (Blueprint $table) {
            $table->dropColumn(['open_to_play', 'game_nickname', 'game_presence_at']);
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['games_enabled', 'show_table_label_in_games']);
        });
    }
};
