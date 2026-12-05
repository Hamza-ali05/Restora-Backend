<?php

namespace App\Models;

use App\Enums\GameScope;
use App\Enums\GameStatus;
use App\Enums\GameType;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Game extends Model
{
    use BelongsToTenant, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'game_type',
        'status',
        'host_table_session_id',
        'max_players',
        'scope',
        'state',
        'version',
        'turn_player_id',
        'winner_player_id',
        'started_at',
        'finished_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'game_type' => GameType::class,
            'status' => GameStatus::class,
            'scope' => GameScope::class,
            'state' => 'array',
            'max_players' => 'integer',
            'version' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function hostSession(): BelongsTo
    {
        return $this->belongsTo(TableSession::class, 'host_table_session_id');
    }

    public function players(): HasMany
    {
        return $this->hasMany(GamePlayer::class);
    }

    public function invites(): HasMany
    {
        return $this->hasMany(GameInvite::class);
    }

    public function turnPlayer(): BelongsTo
    {
        return $this->belongsTo(GamePlayer::class, 'turn_player_id');
    }

    public function winnerPlayer(): BelongsTo
    {
        return $this->belongsTo(GamePlayer::class, 'winner_player_id');
    }
}
