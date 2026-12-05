<?php

namespace App\Models;

use App\Enums\GameInviteStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GameInvite extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'game_id',
        'from_table_session_id',
        'to_table_session_id',
        'status',
        'expires_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => GameInviteStatus::class,
            'expires_at' => 'datetime',
        ];
    }

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    public function fromSession(): BelongsTo
    {
        return $this->belongsTo(TableSession::class, 'from_table_session_id');
    }

    public function toSession(): BelongsTo
    {
        return $this->belongsTo(TableSession::class, 'to_table_session_id');
    }
}
