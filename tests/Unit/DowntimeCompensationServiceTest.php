<?php

namespace Tests\Unit;

use App\Services\DowntimeCompensationService;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DowntimeCompensationServiceTest extends TestCase
{
    public function test_no_overlap_when_subscription_ends_before_downtime_starts(): void
    {
        $seconds = DowntimeCompensationService::overlapSeconds(
            Carbon::parse('2026-12-01 00:00:00'),
            Carbon::parse('2026-12-01 01:00:00'),
            Carbon::parse('2026-12-02 00:00:00'),
            Carbon::parse('2026-12-02 06:00:00'),
        );

        $this->assertSame(0, $seconds);
    }

    public function test_no_overlap_when_subscription_starts_after_downtime_ends(): void
    {
        $seconds = DowntimeCompensationService::overlapSeconds(
            Carbon::parse('2026-12-03 00:00:00'),
            Carbon::parse('2026-12-03 01:00:00'),
            Carbon::parse('2026-12-02 00:00:00'),
            Carbon::parse('2026-12-02 06:00:00'),
        );

        $this->assertSame(0, $seconds);
    }

    public function test_partial_overlap_at_the_start_of_downtime(): void
    {
        // Subscription runs 05:00-09:00, downtime runs 07:00-12:00 -- only the
        // last 2 hours of the subscription's own window were actually lost.
        $seconds = DowntimeCompensationService::overlapSeconds(
            Carbon::parse('2026-12-02 05:00:00'),
            Carbon::parse('2026-12-02 09:00:00'),
            Carbon::parse('2026-12-02 07:00:00'),
            Carbon::parse('2026-12-02 12:00:00'),
        );

        $this->assertSame(2 * 3600, $seconds);
    }

    public function test_partial_overlap_at_the_end_of_downtime(): void
    {
        // Subscription runs 10:00-14:00, downtime runs 07:00-12:00 -- only the
        // first 2 hours of the subscription's own window were lost.
        $seconds = DowntimeCompensationService::overlapSeconds(
            Carbon::parse('2026-12-02 10:00:00'),
            Carbon::parse('2026-12-02 14:00:00'),
            Carbon::parse('2026-12-02 07:00:00'),
            Carbon::parse('2026-12-02 12:00:00'),
        );

        $this->assertSame(2 * 3600, $seconds);
    }

    public function test_subscription_fully_contained_inside_downtime_loses_its_whole_window(): void
    {
        $seconds = DowntimeCompensationService::overlapSeconds(
            Carbon::parse('2026-12-02 08:00:00'),
            Carbon::parse('2026-12-02 09:00:00'),
            Carbon::parse('2026-12-02 00:00:00'),
            Carbon::parse('2026-12-02 23:59:59'),
        );

        $this->assertSame(3600, $seconds);
    }

    public function test_downtime_fully_contained_inside_a_longer_subscription_window(): void
    {
        // A subscriber who bought a long-validity package and was already
        // mid-window when a short outage struck loses exactly the outage's
        // own duration, not the whole subscription.
        $seconds = DowntimeCompensationService::overlapSeconds(
            Carbon::parse('2026-12-01 00:00:00'),
            Carbon::parse('2026-12-05 00:00:00'),
            Carbon::parse('2026-12-02 10:00:00'),
            Carbon::parse('2026-12-02 11:30:00'),
        );

        $this->assertSame(90 * 60, $seconds);
    }

    public function test_touching_boundaries_with_no_real_overlap_count_as_zero(): void
    {
        // Subscription ends exactly when downtime begins -- no actual time
        // was lost, this must not be miscounted as a zero-width overlap.
        $seconds = DowntimeCompensationService::overlapSeconds(
            Carbon::parse('2026-12-02 00:00:00'),
            Carbon::parse('2026-12-02 06:00:00'),
            Carbon::parse('2026-12-02 06:00:00'),
            Carbon::parse('2026-12-02 12:00:00'),
        );

        $this->assertSame(0, $seconds);
    }
}
