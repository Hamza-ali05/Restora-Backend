<?php

namespace App\Services;

use App\Enums\EstimateBasis;
use App\Enums\SessionStatus;
use App\Models\TableSession;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class TurnaroundEstimator
{
    /**
     * @return array{estimated_free_at: CarbonImmutable, basis: EstimateBasis}
     */
    public function estimate(TableSession $session, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $prepMid = $this->prepMidpoint();
        $dineMid = $this->dineMidpoint();

        if ($session->food_delivered_at) {
            $estimated = CarbonImmutable::instance($session->food_delivered_at)->addMinutes($dineMid);
            $basis = EstimateBasis::Dining;
        } elseif ($session->first_order_at) {
            $estimated = CarbonImmutable::instance($session->first_order_at)
                ->addMinutes($prepMid + $dineMid);
            $basis = EstimateBasis::Preparing;
        } else {
            $estimated = $now->addMinutes($prepMid + $dineMid);
            $basis = EstimateBasis::Ordering;
        }

        $active = $session->status instanceof SessionStatus
            ? $session->status->isActive()
            : $session->status !== SessionStatus::Closed->value;

        if ($estimated->lt($now) && $active) {
            return [
                'estimated_free_at' => $now->addMinutes($this->overdueGraceMinutes()),
                'basis' => EstimateBasis::Overdue,
            ];
        }

        if ($basis === EstimateBasis::Preparing && $estimated->lt($now)) {
            $estimated = $now;
        }

        return [
            'estimated_free_at' => $estimated,
            'basis' => $basis,
        ];
    }

    /**
     * UI-facing window in minutes from now (earliest/latest).
     *
     * @return array{earliest: int, latest: int}
     */
    public function estimateRange(TableSession $session, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $result = $this->estimate($session, $now);

        if ($result['basis'] === EstimateBasis::Overdue) {
            $grace = $this->overdueGraceMinutes();

            return ['earliest' => $grace, 'latest' => $grace];
        }

        if ($session->food_delivered_at) {
            $anchor = CarbonImmutable::instance($session->food_delivered_at);
            $earliestAt = $anchor->addMinutes($this->dineMin());
            $latestAt = $anchor->addMinutes($this->dineMax());
        } elseif ($session->first_order_at) {
            $anchor = CarbonImmutable::instance($session->first_order_at);
            $earliestAt = $anchor->addMinutes($this->prepMin() + $this->dineMin());
            $latestAt = $anchor->addMinutes($this->prepMax() + $this->dineMax());
        } else {
            $earliestAt = $now->addMinutes($this->prepMin() + $this->dineMin());
            $latestAt = $now->addMinutes($this->prepMax() + $this->dineMax());
        }

        $earliest = max(0, (int) ceil($now->diffInMinutes($earliestAt, false)));
        $latest = max($earliest, (int) ceil($now->diffInMinutes($latestAt, false)));

        return [
            'earliest' => $earliest,
            'latest' => $latest,
        ];
    }

    public function apply(TableSession $session, ?CarbonInterface $now = null): TableSession
    {
        $result = $this->estimate($session, $now);
        $session->forceFill([
            'estimated_free_at' => $result['estimated_free_at'],
            'estimate_basis' => $result['basis'],
        ])->save();

        return $session;
    }

    public function prepMidpoint(): int
    {
        return (int) round(($this->prepMin() + $this->prepMax()) / 2);
    }

    public function dineMidpoint(): int
    {
        return (int) round(($this->dineMin() + $this->dineMax()) / 2);
    }

    public function prepMin(): int
    {
        return (int) config('restora.turnaround.prep_min', 30);
    }

    public function prepMax(): int
    {
        return (int) config('restora.turnaround.prep_max', 40);
    }

    public function dineMin(): int
    {
        return (int) config('restora.turnaround.dine_min', 30);
    }

    public function dineMax(): int
    {
        return (int) config('restora.turnaround.dine_max', 40);
    }

    public function overdueGraceMinutes(): int
    {
        return (int) config('restora.turnaround.overdue_grace_minutes', 10);
    }
}
