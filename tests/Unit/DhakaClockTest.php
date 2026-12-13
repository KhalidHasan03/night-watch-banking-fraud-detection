<?php

namespace Tests\Unit;

use App\Support\DhakaClock;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class DhakaClockTest extends TestCase
{
    public function test_parses_dhaka_timestamp_and_epoch(): void
    {
        $this->assertSame(1796920200, DhakaClock::toEpochSeconds('2026-12-10T22:30:00+06:00'));
        $this->assertSame('2026-12-10', DhakaClock::dateString('2026-12-10T22:30:00+06:00'));
    }

    public function test_hour_bucket_uses_dhaka_time(): void
    {
        $this->assertSame('2026-12-10T23', DhakaClock::hourBucket('2026-12-10T23:59:59+06:00'));
        $this->assertSame('2026-12-11T00', DhakaClock::hourBucket('2026-12-11T00:00:00+06:00'));
    }

    public function test_calendar_date_diff_uses_dhaka_dates(): void
    {
        $this->assertSame(9, DhakaClock::calendarDateDiffDays('2026-12-10T23:20:00+06:00', '2026-12-01'));
        $this->assertSame(0, DhakaClock::calendarDateDiffDays('2026-12-10T00:00:00+06:00', '2026-12-10'));
        $this->assertSame(-1, DhakaClock::calendarDateDiffDays('2026-12-10T00:00:00+06:00', '2026-12-11'));
    }

    public function test_floor_minutes(): void
    {
        $this->assertSame(15, DhakaClock::floorMinutes(
            DhakaClock::toEpochSeconds('2026-12-10T23:20:00+06:00'),
            DhakaClock::toEpochSeconds('2026-12-10T23:05:00+06:00')
        ));
        $this->assertSame(0, DhakaClock::floorMinutes(100, 41));
        $this->assertSame(-1, DhakaClock::floorMinutes(41, 100));
    }

    public function test_rejects_invalid_timestamp(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DhakaClock::parse('2026-12-10T22:30:00Z');
    }

    public function test_rejects_invalid_calendar_date(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DhakaClock::parse('2026-02-30T10:00:00+06:00');
    }
}
