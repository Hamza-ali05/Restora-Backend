<?php

namespace Tests\Unit;

use App\Enums\EstimateBasis;
use App\Enums\SessionStatus;
use App\Models\TableSession;
use App\Services\TurnaroundEstimator;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class TurnaroundEstimatorTest extends TestCase
{
    public function test_no_order_uses_ordering_basis_and_midpoints(): void
    {
        $now = CarbonImmutable::parse('2026-12-03 12:00:00');
        $session = new TableSession([
            'status' => SessionStatus::Open,
            'first_order_at' => null,
            'food_delivered_at' => null,
        ]);

        $estimator = new TurnaroundEstimator;
        $result = $estimator->estimate($session, $now);

        $this->assertSame(EstimateBasis::Ordering, $result['basis']);
        $this->assertTrue($result['estimated_free_at']->equalTo($now->addMinutes(70)));

        $range = $estimator->estimateRange($session, $now);
        $this->assertSame(60, $range['earliest']);
        $this->assertSame(80, $range['latest']);
    }

    public function test_first_order_uses_preparing_basis_and_clamps_to_now(): void
    {
        $now = CarbonImmutable::parse('2026-12-03 12:00:00');
        $session = new TableSession([
            'status' => SessionStatus::Preparing,
            'first_order_at' => $now->subMinutes(100),
            'food_delivered_at' => null,
        ]);

        $estimator = new TurnaroundEstimator;
        $result = $estimator->estimate($session, $now);

        $this->assertSame(EstimateBasis::Overdue, $result['basis']);
        $this->assertTrue($result['estimated_free_at']->equalTo($now->addMinutes(10)));
    }

    public function test_preparing_estimate_from_first_order_at(): void
    {
        $now = CarbonImmutable::parse('2026-12-03 12:00:00');
        $first = $now->subMinutes(10);
        $session = new TableSession([
            'status' => SessionStatus::Preparing,
            'first_order_at' => $first,
            'food_delivered_at' => null,
        ]);

        $estimator = new TurnaroundEstimator;
        $result = $estimator->estimate($session, $now);

        $this->assertSame(EstimateBasis::Preparing, $result['basis']);
        $this->assertTrue($result['estimated_free_at']->equalTo($first->addMinutes(70)));
    }

    public function test_delivered_uses_dining_basis(): void
    {
        $now = CarbonImmutable::parse('2026-12-03 12:00:00');
        $delivered = $now->subMinutes(5);
        $session = new TableSession([
            'status' => SessionStatus::Dining,
            'first_order_at' => $now->subMinutes(40),
            'food_delivered_at' => $delivered,
        ]);

        $estimator = new TurnaroundEstimator;
        $result = $estimator->estimate($session, $now);

        $this->assertSame(EstimateBasis::Dining, $result['basis']);
        $this->assertTrue($result['estimated_free_at']->equalTo($delivered->addMinutes(35)));

        $range = $estimator->estimateRange($session, $now);
        $this->assertSame(25, $range['earliest']);
        $this->assertSame(35, $range['latest']);
    }

    public function test_overdue_range_is_grace_window(): void
    {
        $now = CarbonImmutable::parse('2026-12-03 12:00:00');
        $session = new TableSession([
            'status' => SessionStatus::Dining,
            'first_order_at' => $now->subHours(3),
            'food_delivered_at' => $now->subHours(2),
        ]);

        $estimator = new TurnaroundEstimator;
        $result = $estimator->estimate($session, $now);
        $this->assertSame(EstimateBasis::Overdue, $result['basis']);

        $range = $estimator->estimateRange($session, $now);
        $this->assertSame(10, $range['earliest']);
        $this->assertSame(10, $range['latest']);
    }
}
