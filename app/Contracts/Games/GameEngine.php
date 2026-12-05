<?php

namespace App\Contracts\Games;

use App\Models\GamePlayer;

/**
 * Authoritative game rules (Prompt 19). Free libraries / in-house only — no paid or OAuth APIs.
 *
 * | Game    | Approach | Why |
 * |---------|----------|-----|
 * | Chess   | Composer `ryanhs/chess.php` (MIT chess.js port) wrapped by ChessEngine | Free; validates legal moves, check/checkmate/stalemate, castling, en passant, promotion. Threefold / insufficient material tracked in our wrapper from FEN history where the library is thin. Package is abandoned but adequate; this interface allows a swap. |
 * | Ludo    | Pure in-house LudoEngine | No solid free PHP Ludo library; dice via random_int on the server only (never trust client rolls). |
 * | Snooker | Client simulates physics; server validates turn + resulting state | Full physics authority is impractical; SnookerEngine docblock describes a simplified consistent ruleset (red→colour sequence, scores, fouls, turn switch, ball-count sanity). |
 */
interface GameEngine
{
    /**
     * @param  array{seats: list<string>, player_count: int}  $context
     * @return array<string, mixed>
     */
    public function newState(array $context): array;

    /**
     * Apply a validated move. Throws ValidationException on illegal / out-of-turn moves.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $move
     * @return array<string, mixed>
     */
    public function applyMove(array $state, array $move, GamePlayer $actor): array;

    /**
     * @param  array<string, mixed>  $state
     */
    public function isFinished(array $state): bool;

    /**
     * Seat id of the winner, or null for draw / unfinished.
     *
     * @param  array<string, mixed>  $state
     */
    public function winnerSeat(array $state): ?string;
}
