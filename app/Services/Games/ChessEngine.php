<?php

namespace App\Services\Games;

use App\Contracts\Games\GameEngine;
use App\Models\GamePlayer;
use Illuminate\Validation\ValidationException;
use Ryanhs\Chess\Chess;

class ChessEngine implements GameEngine
{
    public function newState(array $context): array
    {
        $seats = $context['seats'] ?? ['w', 'b'];
        $chess = new Chess;

        return [
            'fen' => $chess->fen(),
            'turn_seat' => 'w',
            'seats' => array_values($seats),
            'moves' => [],
            'fen_history' => [$this->positionKey($chess->fen())],
            'result' => null,
            'winner_seat' => null,
            'in_check' => false,
        ];
    }

    public function applyMove(array $state, array $move, GamePlayer $actor): array
    {
        if (($state['result'] ?? null) !== null) {
            throw ValidationException::withMessages(['move' => ['Game is already finished.']]);
        }

        if ($actor->seat !== ($state['turn_seat'] ?? null)) {
            throw ValidationException::withMessages(['move' => ['Not your turn.']]);
        }

        $chess = new Chess;
        if ($chess->load($state['fen'] ?? '') === false) {
            throw ValidationException::withMessages(['move' => ['Corrupt board state.']]);
        }

        $applied = null;
        if (! empty($move['san']) && is_string($move['san'])) {
            $applied = $chess->move($move['san']);
        } elseif (! empty($move['from']) && ! empty($move['to'])) {
            $payload = [
                'from' => (string) $move['from'],
                'to' => (string) $move['to'],
            ];
            if (! empty($move['promotion'])) {
                $payload['promotion'] = (string) $move['promotion'];
            }
            $applied = $chess->move($payload);
        }

        if (! $applied) {
            throw ValidationException::withMessages(['move' => ['Illegal chess move.']]);
        }

        $fen = $chess->fen();
        $history = $state['fen_history'] ?? [];
        $history[] = $this->positionKey($fen);

        $moves = $state['moves'] ?? [];
        $moves[] = is_array($applied) ? ($applied['san'] ?? json_encode($applied)) : (string) $applied;

        $result = null;
        $winner = null;

        if ($chess->inCheckmate()) {
            $result = 'checkmate';
            $winner = $actor->seat;
        } elseif ($chess->gameOver()) {
            $result = 'draw';
        } elseif ($this->isThreefold($history)) {
            $result = 'draw_repetition';
        } elseif ($this->insufficientMaterial($fen)) {
            $result = 'draw_insufficient';
        }

        return [
            ...$state,
            'fen' => $fen,
            'turn_seat' => $chess->turn(),
            'moves' => $moves,
            'fen_history' => array_slice($history, -40),
            'result' => $result,
            'winner_seat' => $winner,
            'in_check' => $chess->inCheck(),
        ];
    }

    public function isFinished(array $state): bool
    {
        return ($state['result'] ?? null) !== null;
    }

    public function winnerSeat(array $state): ?string
    {
        return $state['winner_seat'] ?? null;
    }

    protected function positionKey(string $fen): string
    {
        $parts = explode(' ', $fen);

        return implode(' ', array_slice($parts, 0, 4));
    }

    /**
     * @param  list<string>  $history
     */
    protected function isThreefold(array $history): bool
    {
        if ($history === []) {
            return false;
        }
        $last = $history[array_key_last($history)];
        $count = 0;
        foreach ($history as $key) {
            if ($key === $last) {
                $count++;
            }
        }

        return $count >= 3;
    }

    protected function insufficientMaterial(string $fen): bool
    {
        $board = explode(' ', $fen)[0] ?? '';
        $pieces = preg_replace('/[^prnbqkPRNBQK]/', '', $board) ?? '';
        $normalized = count_chars(strtolower($pieces), 1);

        // King vs king
        if (($normalized[ord('k')] ?? 0) === 2 && array_sum($normalized) === 2) {
            return true;
        }

        // King + minor vs king
        $minors = ($normalized[ord('n')] ?? 0) + ($normalized[ord('b')] ?? 0);
        if (($normalized[ord('k')] ?? 0) === 2 && $minors === 1 && array_sum($normalized) === 3) {
            return true;
        }

        return false;
    }
}
