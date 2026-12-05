<?php

namespace App\Services\Games;

use App\Contracts\Games\GameEngine;
use App\Models\GamePlayer;
use Illuminate\Validation\ValidationException;

/**
 * Simplified snooker ruleset (Prompt 19):
 * - Two seats (a/b). Client simulates physics and posts resulting_state + claim.
 * - Server validates: actor is on turn; reds remaining then colours order; score deltas match
 *   claimed pots/fouls; ball counts never increase; fouls award 4–7 to opponent and switch turn;
 *   after a red is potted, next legal object is a colour then back to reds; when reds are gone,
 *   colours must be cleared in ascending value order (yellow…black).
 * - Frame ends when all object balls are cleared or a player concedes via claim.concede=true.
 */
class SnookerEngine implements GameEngine
{
    /** @var array<string, int> */
    protected const COLOUR_VALUES = [
        'yellow' => 2,
        'green' => 3,
        'brown' => 4,
        'blue' => 5,
        'pink' => 6,
        'black' => 7,
    ];

    public function newState(array $context): array
    {
        $seats = array_values($context['seats'] ?? ['a', 'b']);

        return [
            'seats' => $seats,
            'turn_seat' => $seats[0],
            'scores' => array_fill_keys($seats, 0),
            'reds_remaining' => 15,
            'colours_on_table' => array_keys(self::COLOUR_VALUES),
            'phase' => 'red', // red | colour_free | colours_clearance
            'on_colour_after_red' => false,
            'result' => null,
            'winner_seat' => null,
            'log' => [],
        ];
    }

    public function applyMove(array $state, array $move, GamePlayer $actor): array
    {
        if (($state['result'] ?? null) !== null) {
            throw ValidationException::withMessages(['move' => ['Frame already finished.']]);
        }

        if ($actor->seat !== ($state['turn_seat'] ?? null)) {
            throw ValidationException::withMessages(['move' => ['Not your turn.']]);
        }

        $resulting = $move['resulting_state'] ?? null;
        if (! is_array($resulting)) {
            throw ValidationException::withMessages(['move' => ['resulting_state is required.']]);
        }

        $claim = is_array($move['claim'] ?? null) ? $move['claim'] : [];

        if (! empty($claim['concede'])) {
            $opponent = $this->otherSeat($state, $actor->seat);
            $state['result'] = 'concede';
            $state['winner_seat'] = $opponent;
            $state['log'][] = $actor->display_name.' conceded.';

            return $state;
        }

        $potted = array_values(array_filter(
            is_array($claim['potted'] ?? null) ? $claim['potted'] : [],
            fn ($b) => is_string($b),
        ));
        $foul = (bool) ($claim['foul'] ?? false);

        $next = $state;
        $next['reds_remaining'] = (int) ($resulting['reds_remaining'] ?? $state['reds_remaining']);
        $next['colours_on_table'] = array_values($resulting['colours_on_table'] ?? $state['colours_on_table']);
        $next['scores'] = $resulting['scores'] ?? $state['scores'];
        $next['phase'] = $resulting['phase'] ?? $state['phase'];
        $next['on_colour_after_red'] = (bool) ($resulting['on_colour_after_red'] ?? false);

        if ($next['reds_remaining'] > (int) $state['reds_remaining']) {
            throw ValidationException::withMessages(['move' => ['Reds cannot increase.']]);
        }
        if (count($next['colours_on_table']) > count($state['colours_on_table'])) {
            throw ValidationException::withMessages(['move' => ['Colours cannot reappear.']]);
        }

        $deltaSelf = (int) ($next['scores'][$actor->seat] ?? 0) - (int) ($state['scores'][$actor->seat] ?? 0);
        $opponent = $this->otherSeat($state, $actor->seat);
        $deltaOpp = (int) ($next['scores'][$opponent] ?? 0) - (int) ($state['scores'][$opponent] ?? 0);

        if ($foul) {
            $foulPoints = max(4, min(7, (int) ($claim['foul_points'] ?? 4)));
            if ($deltaOpp !== $foulPoints || $deltaSelf !== 0) {
                throw ValidationException::withMessages(['move' => ['Foul scoring mismatch.']]);
            }
            $next['turn_seat'] = $opponent;
            $next['on_colour_after_red'] = false;
            $next['phase'] = $next['reds_remaining'] > 0 ? 'red' : 'colours_clearance';
            $next['log'] = [...($state['log'] ?? []), $actor->display_name.' foul (+'.$foulPoints.' to opponent)'];

            return $this->maybeFinish($next);
        }

        $expected = $this->expectedPoints($state, $potted);
        if ($deltaSelf !== $expected || $deltaOpp !== 0) {
            throw ValidationException::withMessages(['move' => ['Score delta does not match pots.']]);
        }

        // Ball count consistency with pots
        $redsPotted = count(array_filter($potted, fn ($b) => $b === 'red'));
        if ((int) $state['reds_remaining'] - $redsPotted !== $next['reds_remaining']) {
            throw ValidationException::withMessages(['move' => ['Red count mismatch.']]);
        }

        foreach ($potted as $ball) {
            if ($ball === 'red') {
                if (($state['phase'] ?? '') === 'colours_clearance' || ($state['on_colour_after_red'] ?? false)) {
                    throw ValidationException::withMessages(['move' => ['Illegal red pot.']]);
                }

                continue;
            }
            if (! isset(self::COLOUR_VALUES[$ball])) {
                throw ValidationException::withMessages(['move' => ['Unknown ball '.$ball]]);
            }
            if (($state['phase'] ?? '') === 'red' && ! ($state['on_colour_after_red'] ?? false) && $redsPotted === 0) {
                throw ValidationException::withMessages(['move' => ['Must pot a red before a colour.']]);
            }
        }

        if ($potted === []) {
            // Miss — switch turn
            $next['turn_seat'] = $opponent;
            $next['on_colour_after_red'] = false;
            $next['phase'] = $next['reds_remaining'] > 0 ? 'red' : 'colours_clearance';
        } else {
            $last = $potted[array_key_last($potted)];
            if ($last === 'red') {
                $next['on_colour_after_red'] = true;
                $next['phase'] = 'colour_free';
                // Same player continues
            } elseif (($state['phase'] ?? '') === 'colours_clearance') {
                $order = array_keys(self::COLOUR_VALUES);
                $expectedNext = null;
                foreach ($order as $c) {
                    if (in_array($c, $state['colours_on_table'], true)) {
                        $expectedNext = $c;
                        break;
                    }
                }
                if ($last !== $expectedNext) {
                    throw ValidationException::withMessages(['move' => ['Colours must be cleared in order.']]);
                }
                $next['colours_on_table'] = array_values(array_filter(
                    $next['colours_on_table'],
                    fn ($c) => $c !== $last,
                ));
                // Continue same player on clearance
            } else {
                // Colour after red — replace colour conceptually (still on table list in full snooker);
                // simplified: keep colours list, switch back to reds if any remain.
                $next['on_colour_after_red'] = false;
                $next['phase'] = $next['reds_remaining'] > 0 ? 'red' : 'colours_clearance';
            }
        }

        $next['log'] = [...($state['log'] ?? []), $actor->display_name.' shot: '.implode(',', $potted ?: ['miss'])];

        return $this->maybeFinish($next);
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
     * @param  list<string>  $potted
     */
    protected function expectedPoints(array $state, array $potted): int
    {
        $sum = 0;
        foreach ($potted as $ball) {
            if ($ball === 'red') {
                $sum += 1;
            } else {
                $sum += self::COLOUR_VALUES[$ball] ?? 0;
            }
        }

        return $sum;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    protected function otherSeat(array $state, string $seat): string
    {
        foreach ($state['seats'] ?? [] as $s) {
            if ((string) $s !== $seat) {
                return (string) $s;
            }
        }

        return $seat;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    protected function maybeFinish(array $state): array
    {
        if ((int) ($state['reds_remaining'] ?? 0) === 0 && ($state['colours_on_table'] ?? []) === []) {
            $scores = $state['scores'] ?? [];
            arsort($scores);
            $winner = array_key_first($scores);
            $vals = array_values($scores);
            if (count($vals) >= 2 && $vals[0] === $vals[1]) {
                $state['result'] = 'draw';
                $state['winner_seat'] = null;
            } else {
                $state['result'] = 'win';
                $state['winner_seat'] = $winner;
            }
        }

        return $state;
    }
}
