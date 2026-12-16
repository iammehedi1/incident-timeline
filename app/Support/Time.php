<?php

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Time zone arithmetic. Mirror of resources/ts/core/time.ts (seconds here, milliseconds there).
 *
 * @phpstan-type Wall array{y: int, mo: int, d: int, h: int, mi: int, s: int}
 * @phpstan-type WallResolution array{t: int, kind: 'exact'|'ambiguous'|'gap', candidates: list<int>}
 */
final class Time
{
    private const DAY = 86400;

    /** @var array<string, DateTimeZone> */
    private static array $zones = [];

    /** Area/Location names only (plus UTC): abbreviations such as CST mean different zones in different places. */
    public static function isZone(string $tz): bool
    {
        if (! preg_match('/^(UTC|[A-Za-z_]+(\/[A-Za-z0-9_+-]+)+)$/', $tz)) {
            return false;
        }
        try {
            self::zone($tz);

            return true;
        } catch (Exception) {
            return false;
        }
    }

    private static function zone(string $tz): DateTimeZone
    {
        return self::$zones[$tz] ??= new DateTimeZone($tz);
    }

    /** UTC offset of tz at an instant, in minutes east of UTC. */
    public static function offsetMinutes(int $t, string $tz): int
    {
        return intdiv(self::zone($tz)->getOffset(new DateTimeImmutable('@'.$t)), 60);
    }

    public static function formatOffset(int $min): string
    {
        $abs = abs($min);

        return ($min < 0 ? '-' : '+').sprintf('%02d:%02d', intdiv($abs, 60), $abs % 60);
    }

    public static function toIso(int $t): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $t);
    }

    public static function parseIso(string $iso): int
    {
        return (new DateTimeImmutable($iso))->getTimestamp();
    }

    /** @return array{wall: string, offset: string} */
    public static function zoned(string $iso, string $tz): array
    {
        $local = (new DateTimeImmutable($iso))->setTimezone(self::zone($tz));

        return ['wall' => $local->format('Y-m-d H:i:s'), 'offset' => $local->format('P')];
    }

    /** "2026-11-12 14:02:00 UTC (2026-11-12 08:02:00 America/Chicago, UTC-06:00)" */
    public static function format(string $iso, string $tz): string
    {
        $local = self::zoned($iso, $tz);

        return self::zoned($iso, 'UTC')['wall'].' UTC ('.$local['wall'].' '.$tz.', UTC'.$local['offset'].')';
    }

    /** @param Wall $w */
    public static function wallString(array $w): string
    {
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $w['y'], $w['mo'], $w['d'], $w['h'], $w['mi'], $w['s']);
    }

    /**
     * The wall time read as if it were UTC. Unlike gmmktime(), four-digit years below 100 stay as written.
     *
     * @param  Wall  $w
     */
    public static function utcTimestamp(array $w): int
    {
        return (new DateTimeImmutable('@0'))->setDate($w['y'], $w['mo'], $w['d'])->setTime($w['h'], $w['mi'], $w['s'])->getTimestamp();
    }

    /** @param Wall $w */
    public static function validWall(array $w): bool
    {
        return checkdate($w['mo'], $w['d'], $w['y']) && $w['h'] <= 23 && $w['mi'] <= 59 && $w['s'] <= 59;
    }

    /**
     * Wall time in tz to an instant. Ambiguous wall times (DST ends) return both instants and pick the
     * earlier; wall times inside a DST gap move forward by the gap, as PHP and Carbon do.
     *
     * @param  Wall  $w
     * @return WallResolution
     */
    public static function resolveWall(array $w, string $tz): array
    {
        $asUtc = self::utcTimestamp($w);
        $before = self::offsetMinutes($asUtc - self::DAY, $tz);
        $offsets = array_unique([$before, self::offsetMinutes($asUtc, $tz), self::offsetMinutes($asUtc + self::DAY, $tz)]);
        $candidates = [];
        foreach ($offsets as $o) {
            $t = $asUtc - $o * 60;
            if (self::offsetMinutes($t, $tz) * 60 === $asUtc - $t) {
                $candidates[] = $t;
            }
        }
        $candidates = array_values(array_unique($candidates));
        sort($candidates);
        if (count($candidates) === 1) {
            return ['t' => $candidates[0], 'kind' => 'exact', 'candidates' => $candidates];
        }
        if (count($candidates) > 1) {
            return ['t' => $candidates[0], 'kind' => 'ambiguous', 'candidates' => $candidates];
        }

        return ['t' => $asUtc - $before * 60, 'kind' => 'gap', 'candidates' => []];
    }

    /** "2026-11-12T08:02[:00]" read as wall time in tz, as ISO UTC; null when malformed or inside a DST gap. */
    public static function localToUtcIso(string $local, string $tz): ?string
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?$/', $local, $m)) {
            return null;
        }
        $w = ['y' => (int) $m[1], 'mo' => (int) $m[2], 'd' => (int) $m[3], 'h' => (int) $m[4], 'mi' => (int) $m[5], 's' => (int) ($m[6] ?? 0)];
        if (! self::validWall($w)) {
            return null;
        }
        $r = self::resolveWall($w, $tz);

        return $r['kind'] === 'gap' ? null : self::toIso($r['t']);
    }

    /** "28m 00s", "1h 05m", "45s", "2d 03h". */
    public static function duration(int|float $seconds): string
    {
        $sign = $seconds < 0 ? '-' : '';
        $s = (int) abs(round($seconds));
        $d = intdiv($s, 86400);
        $s -= $d * 86400;
        $h = intdiv($s, 3600);
        $s -= $h * 3600;
        $m = intdiv($s, 60);
        $s -= $m * 60;
        if ($d) {
            return sprintf('%s%dd %02dh', $sign, $d, $h);
        }
        if ($h) {
            return sprintf('%s%dh %02dm', $sign, $h, $m);
        }
        if ($m) {
            return sprintf('%s%dm %02ds', $sign, $m, $s);
        }

        return $sign.$s.'s';
    }
}
