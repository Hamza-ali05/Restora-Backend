<?php

namespace App\Services\Games;

use App\Contracts\Games\GameEngine;
use App\Models\GamePlayer;
use Illuminate\Validation\ValidationException;

/**
 * Simplified 4-token Ludo per seat on a 52-cell main track + home stretch of 6.
 * Tokens start in yard (-1). Need a 6 to enter. Exact roll to finish.
 */
class LudoEngine implements GameEngine
{
    public const TRACK = 52;

    public const HOME_LEN = 6;

    public function newState(array $context): array
    {
        $seats = array_values($context['seats'] ?? ['0', '1']);
        $tokens = [];
        foreach ($seats as $seat) {
            $tokens[$seat] = [-1, -1, -1, -1];
        }

        return [
            'seats' => $seats,
            'tokens' => $tokens,
            'turn_seat' => $seats[0],
            'dice' => null,
            'pending_roll' => true,
            'log' => [],
            'result' => null,
            'winner_seat' => null,
            'finished' => [],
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

        $action = (string) ($move['action'] ?? '');

        return match ($action) {
            'roll' => $this->roll($state, $actor),
            'move' => $this->moveToken($state, $move, $actor),
            default => throw ValidationException::withMessages(['move' => ['Unknown Ludo action.']]),
        };
    }

    public function isFinished(array $state): bool
    {
        return ($state['result'] ?? null) !== null;
    }

    public function winnerSeat(array $state): ?string
    {
        return $state['winner_seat'] ?? null;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    protected function roll(array $state, GamePlayer $actor): array
    {
        if (! ($state['pending_roll'] ?? false)) {
            throw ValidationException::withMessages(['move' => ['Dice already rolled; move a token.']]);
        }

        // Ignore any client-supplied dice.
        $dice = random_int(1, 6);
        $state['dice'] = $dice;
        $state['pending_roll'] = false;
        $state['log'][] = $actor->display_name.' rolled '.$dice;

        $movable = $this->movableIndexes($state, $actor->seat, $dice);
        if ($movable === []) {
            $state['log'][] = 'No legal moves; turn passes.';
            $state = $this->advanceTurn($state, extraTurn: false);

            return $state;
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $move
     * @return array<string, mixed>
     */
    protected function moveToken(array $state, array $move, GamePlayer $actor): array
    {
        if ($state['pending_roll'] ?? true) {
            throw ValidationException::withMessages(['move' => ['Roll the dice first.']]);
        }

        $dice = (int) ($state['dice'] ?? 0);
        $index = (int) ($move['piece_index'] ?? -1);
        $movable = $this->movableIndexes($state, $actor->seat, $dice);
        if (! in_array($index, $movable, true)) {
            throw ValidationException::withMessages(['move' => ['That token cannot move.']]);
        }

        $pos = (int) $state['tokens'][$actor->seat][$index];
        $entry = $this->entryCell($actor->seat);

        if ($pos < 0) {
            $state['tokens'][$actor->seat][$index] = $entry;
        } else {
            $next = $this->advancePosition($pos, $dice, $actor->seat);
            if ($next === null) {
                throw ValidationException::withMessages(['move' => ['Invalid advance.']]);
            }
            $state['tokens'][$actor->seat][$index] = $next;

            if ($next >= self::TRACK) {
                $finished = $state['finished'][$actor->seat] ?? 0;
                $state['finished'][$actor->seat] = $finished + 1;
                if ($state['finished'][$actor->seat] >= 4) {
                    $state['result'] = 'win';
                    $state['winner_seat'] = $actor->seat;
                    $state['log'][] = $actor->display_name.' finished all tokens.';

                    return $state;
                }
            } else {
                $state = $this->captureOpponents($state, $actor->seat, $next);
            }
        }

        $extra = $dice === 6;
        $state['log'][] = $actor->display_name.' moved token '.$index;
        $state = $this->advanceTurn($state, extraTurn: $extra);

        return $state;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<int>
     */
    protected function movableIndexes(array $state, string $seat, int $dice): array
    {
        $tokens = $state['tokens'][$seat] ?? [];
        $out = [];
        foreach ($tokens as $i => $pos) {
            $pos = (int) $pos;
            if ($pos < 0) {
                if ($dice === 6) {
                    $out[] = (int) $i;
                }

                continue;
            }
            if ($this->advancePosition($pos, $dice, $seat) !== null) {
                $out[] = (int) $i;
            }
        }

        return $out;
    }

    protected function entryCell(string $seat): int
    {
        $idx = (int) $seat;

        return ($idx * 13) % self::TRACK;
    }

    protected function advancePosition(int $pos, int $dice, string $seat): ?int
    {
        if ($pos >= self::TRACK) {
            return null;
        }

        $homeStart = self::TRACK; // logical home stretch starts at 52..57
        // Simplified: once past entry after a full lap, enter home. Track progress via offset from entry.
        $entry = $this->entryCell($seat);
        $distanceFromEntry = ($pos - $entry + self::TRACK) % self::TRACK;

        // Treat positions already in home stretch as 52+
        if ($pos >= self::TRACK) {
            $homePos = $pos - self::TRACK;
            $next = $homePos + $dice;
            if ($next > self::HOME_LEN) {
                return null;
            }
            if ($next === self::HOME_LEN) {
                return self::TRACK + self::HOME_LEN; // finished marker (>= TRACK means home/done)
            }

            return self::TRACK + $next;
        }

        // Enter home stretch when completing nearly a lap (distance + dice crosses TRACK-1)
        if ($distanceFromEntry + $dice > self::TRACK - 1) {
            $intoHome = ($distanceFromEntry + $dice) - (self::TRACK - 1);
            if ($intoHome > self::HOME_LEN) {
                return null;
            }
            if ($intoHome === self::HOME_LEN) {
                return self::TRACK + self::HOME_LEN;
            }

            return self::TRACK + $intoHome;
        }

        return ($pos + $dice) % self::TRACK;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    protected function captureOpponents(array $state, string $seat, int $cell): array
    {
        if ($cell >= self::TRACK) {
            return $state;
        }

        foreach ($state['tokens'] as $otherSeat => $tokens) {
            if ((string) $otherSeat === $seat) {
                continue;
            }
            foreach ($tokens as $i => $pos) {
                if ((int) $pos === $cell) {
                    $state['tokens'][$otherSeat][$i] = -1;
                    $state['log'][] = 'Captured opponent token on '.$cell;
                }
            }
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    protected function advanceTurn(array $state, bool $extraTurn): array
    {
        $state['dice'] = null;
        $state['pending_roll'] = true;

        if ($extraTurn) {
            return $state;
        }

        $seats = $state['seats'] ?? [];
        $current = $state['turn_seat'] ?? ($seats[0] ?? '0');
        $idx = array_search($current, $seats, true);
        $next = $seats[(($idx === false ? 0 : $idx) + 1) % max(count($seats), 1)] ?? $current;
        $state['turn_seat'] = $next;

        return $state;
    }
}
