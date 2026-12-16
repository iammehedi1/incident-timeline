<?php

namespace Tests\Unit;

use App\Support\Time;
use PHPUnit\Framework\TestCase;

class TimeTest extends TestCase
{
    private const ZONES = ['UTC', 'America/Chicago', 'Europe/London', 'Asia/Kolkata', 'Australia/Lord_Howe', 'America/St_Johns', 'Asia/Kathmandu', 'Pacific/Chatham'];

    /** Property: every instant is a candidate of its own wall time, in every zone (seeded, reproducible). */
    public function test_every_instant_round_trips_through_its_wall_time(): void
    {
        mt_srand(7);
        for ($k = 0; $k < 4000; $k++) {
            $tz = self::ZONES[$k % count(self::ZONES)];
            $t = gmmktime(0, 0, 0, 1, 1, 2026) + mt_rand(0, 365 * 86400);
            [$d, $clock] = explode(' ', Time::zoned(Time::toIso($t), $tz)['wall']);
            [$y, $mo, $dd] = array_map('intval', explode('-', $d));
            [$h, $mi, $s] = array_map('intval', explode(':', $clock));
            $res = Time::resolveWall(['y' => $y, 'mo' => $mo, 'd' => $dd, 'h' => $h, 'mi' => $mi, 's' => $s], $tz);
            $this->assertContains($t, $res['candidates'], "$tz ".Time::toIso($t));
        }
    }

    public function test_dst_edges(): void
    {
        $amb = Time::resolveWall(['y' => 2026, 'mo' => 11, 'd' => 1, 'h' => 1, 'mi' => 30, 's' => 0], 'America/Chicago');
        $this->assertSame('ambiguous', $amb['kind']);
        $this->assertSame(['2026-11-01T06:30:00Z', '2026-11-01T07:30:00Z'], array_map(Time::toIso(...), $amb['candidates']));
        $gap = Time::resolveWall(['y' => 2026, 'mo' => 3, 'd' => 8, 'h' => 2, 'mi' => 30, 's' => 0], 'America/Chicago');
        $this->assertSame('gap', $gap['kind']);
        $this->assertSame('2026-03-08T08:30:00Z', Time::toIso($gap['t']));
        $this->assertSame('ambiguous', Time::resolveWall(['y' => 2026, 'mo' => 4, 'd' => 5, 'h' => 1, 'mi' => 45, 's' => 0], 'Australia/Lord_Howe')['kind']);
        $this->assertNull(Time::localToUtcIso('2026-03-08T02:30', 'America/Chicago'));
        $this->assertNull(Time::localToUtcIso('2026-02-30T08:00', 'UTC'));
        $this->assertSame('2026-11-12T14:02:00Z', Time::localToUtcIso('2026-11-12T08:02', 'America/Chicago'));
    }

    public function test_formatting(): void
    {
        $this->assertSame('2026-11-12 23:45:00 UTC (2026-11-13 05:15:00 Asia/Kolkata, UTC+05:30)', Time::format('2026-11-12T23:45:00Z', 'Asia/Kolkata'));
        $this->assertSame(['0s', '21m 00s', '3h 05m', '-1m 30s', '1d 01h'], array_map(Time::duration(...), [0, 1260, 11100, -90, 90000]));
        $this->assertFalse(Time::isZone('CST'));
        $this->assertFalse(Time::isZone('Mars/Olympus'));
        $this->assertTrue(Time::isZone('America/Argentina/Buenos_Aires'));
    }

    public function test_years_before_100_round_trip(): void
    {
        $t = (new \DateTimeImmutable('0099-01-01T00:00:00Z'))->getTimestamp();
        $this->assertSame('0099-01-01T00:00:00Z', Time::toIso($t));
        $this->assertSame([$t], Time::resolveWall(['y' => 99, 'mo' => 1, 'd' => 1, 'h' => 0, 'mi' => 0, 's' => 0], 'UTC')['candidates']);
        $this->assertSame('0099-01-01 00:00:00', Time::zoned(Time::toIso($t), 'UTC')['wall']);
        $this->assertSame($t, Time::utcTimestamp(['y' => 99, 'mo' => 1, 'd' => 1, 'h' => 0, 'mi' => 0, 's' => 0]));
        $this->assertSame('0099-01-01 00:00:00', Time::wallString(['y' => 99, 'mo' => 1, 'd' => 1, 'h' => 0, 'mi' => 0, 's' => 0]));
    }
}
