<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Paste-to-evidence: server log lines to timeline entries with UTC times.
 * Mirror of resources/ts/core/import.ts; tests/fixtures/import/* holds the shared expected output.
 * Lengths count characters (mb_*), the TypeScript side counts UTF-16 units: they differ only for
 * characters outside the Basic Multilingual Plane.
 *
 * @phpstan-import-type Wall from Time
 *
 * @phpstan-type Record array{line: int, lineEnd: int, format: string, wall: Wall, offset: ?int, label: ?string, level: string, text: string, cont: list<string>}
 * @phpstan-type Entry array{line: int, line_end: int, format: string, source: string, level: string, occurred_at: string, last_occurred_at: ?string, count: int, time_basis: string, zone: string, notes: list<string>, body: string}
 * @phpstan-type Options array{assumeZone: string, redact?: bool, collapseSeconds?: int, includeSuccess?: bool, window?: array{start: string, end: ?string}|null, maxEntries?: int}
 */
final class LogImport
{
    public const FORMATS = ['access', 'nginx_error', 'apache_error', 'php_fpm', 'fpm_slowlog', 'php_error', 'iso'];

    public const FORMAT_LABELS = [
        'access' => 'access log',
        'nginx_error' => 'nginx error log',
        'apache_error' => 'Apache error log',
        'php_fpm' => 'php-fpm log',
        'fpm_slowlog' => 'php-fpm slow log',
        'php_error' => 'PHP error log',
        'iso' => 'application log',
    ];

    public const MAX_INPUT_BYTES = 2_000_000;

    public const MAX_LINE_LENGTH = 16_384;

    public const MAX_BODY = 1_000;

    public const MAX_ENTRIES = 500;

    public const MAX_UNPARSED = 1000;

    public const MAX_WARNINGS = 1000;

    private const MONTHS = ['Jan' => 1, 'Feb' => 2, 'Mar' => 3, 'Apr' => 4, 'May' => 5, 'Jun' => 6, 'Jul' => 7, 'Aug' => 8, 'Sep' => 9, 'Oct' => 10, 'Nov' => 11, 'Dec' => 12];

    private const RX = [
        'access' => '/^(\S+) \S+ \S+ \[(\d{2})\/([A-Z][a-z]{2})\/(\d{4}):(\d{2}):(\d{2}):(\d{2}) ([+-])(\d{2})(\d{2})\] "([^"]*)" (\d{3}) (\S+)(.*)$/',
        'nginx_error' => '/^(\d{4})\/(\d{2})\/(\d{2}) (\d{2}):(\d{2}):(\d{2}) \[(\w+)\] \d+#\d+: (?:\*\d+ )?(.*)$/',
        'apache_error' => '/^\[[A-Z][a-z]{2} ([A-Z][a-z]{2}) +(\d{1,2}) (\d{2}):(\d{2}):(\d{2})(?:\.\d+)? (\d{4})\] \[(?:([\w-]+):)?(\w+)\](?: \[pid [^\]]+\])?(?: \[client [^\]]+\])? (.*)$/',
        'fpm_slowlog' => '/^\[(\d{2})-([A-Z][a-z]{2})-(\d{4}) (\d{2}):(\d{2}):(\d{2})\] +\[pool ([^\]]+)\] pid (\d+)$/',
        'php_fpm' => '/^\[(\d{2})-([A-Z][a-z]{2})-(\d{4}) (\d{2}):(\d{2}):(\d{2})(?:\.\d+)?\] ([A-Z]+): (.*)$/',
        'php_error' => '/^\[(\d{2})-([A-Z][a-z]{2})-(\d{4}) (\d{2}):(\d{2}):(\d{2})(?: ([A-Za-z][A-Za-z0-9_\/+-]*))?\] (.*)$/',
        'iso' => '/^\[?(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2}):(\d{2})(?:[.,]\d+)?(Z| ?UTC|[+-]\d{2}:?\d{2})?\]? +(.*)$/',
    ];

    private const CONTINUATION = '/^(\s|#\d|Stack trace:|\[0x[0-9a-fA-F]+\]|script_filename = |thrown in|Next )/';

    private const IPV4 = '/(?<![\w.])(?:\d{1,3}\.){3}\d{1,3}(?![\w.])/';

    private const IPV6 = '/(?<![\w:])(?:[0-9a-fA-F]{1,4}:){7}[0-9a-fA-F]{1,4}(?![\w:])|(?<![\w:])(?:[0-9a-fA-F]{1,4}:){1,6}:(?:[0-9a-fA-F]{1,4}(?::[0-9a-fA-F]{1,4}){0,5})?(?![\w:])|(?<![\w:])::(?:[0-9a-fA-F]{1,4}(?::[0-9a-fA-F]{1,4}){0,6})(?![\w:])/';

    /** @var array<string, string> */
    private array $ips = [];

    /**
     * @param  Options  $opts
     * @return array{entries: list<Entry>, unparsed: list<array{line: int, text: string}>, warnings: list<array{code: string, line: int, message: string}>, stats: array<string, mixed>}
     */
    public static function parse(string $input, array $opts): array
    {
        return (new self)->run($input, $opts);
    }

    private static function levelOf(string $token): string
    {
        $t = strtolower($token);
        if (preg_match('/emerg|alert|crit|fatal|parse|err/', $t)) {
            return 'error';
        }

        return preg_match('/warn|deprecated/', $t) ? 'warn' : 'info';
    }

    /**
     * @param  Wall  $wall
     * @return Record|false
     */
    private static function rec(int $line, string $format, array $wall, string $level, string $body, ?int $offset = null, ?string $label = null): array|false
    {
        if (! Time::validWall($wall)) {
            return false;
        }

        return ['line' => $line, 'lineEnd' => $line, 'format' => $format, 'wall' => $wall, 'offset' => $offset, 'label' => $label, 'level' => $level, 'text' => $body, 'cont' => []];
    }

    /** @return Record|false|null null when no format matches, false when the date does not exist */
    private static function readHeader(string $text, int $line): array|false|null
    {
        $w = fn ($y, $mo, $d, $h, $mi, $s) => ['y' => (int) $y, 'mo' => (int) $mo, 'd' => (int) $d, 'h' => (int) $h, 'mi' => (int) $mi, 's' => (int) $s];
        if (preg_match(self::RX['access'], $text, $m)) {
            $mo = self::MONTHS[$m[3]] ?? null;
            if (! $mo) {
                return null;
            }
            $off = ($m[8] === '-' ? -1 : 1) * ((int) $m[9] * 60 + (int) $m[10]);
            $status = (int) $m[12];
            $req = preg_match('/^(\S+) (\S+)/', $m[11], $r) ? $r[1].' '.$r[2] : '"'.$m[11].'"';
            $rt = preg_match('/\s(\d+\.\d{3})\s*$/', $m[14], $t) ? ' in '.$t[1].' s' : '';

            return self::rec($line, 'access', $w($m[4], $mo, $m[2], $m[5], $m[6], $m[7]),
                $status >= 500 ? 'error' : ($status >= 400 ? 'warn' : 'info'), $req.' '.$status.$rt, $off);
        }
        if (preg_match(self::RX['nginx_error'], $text, $m)) {
            return self::rec($line, 'nginx_error', $w($m[1], $m[2], $m[3], $m[4], $m[5], $m[6]), self::levelOf($m[7]), $m[8]);
        }
        if (preg_match(self::RX['apache_error'], $text, $m)) {
            $mo = self::MONTHS[$m[1]] ?? null;
            if (! $mo) {
                return null;
            }
            $tag = $m[7] !== '' ? '['.$m[7].':'.$m[8].'] ' : '['.$m[8].'] ';

            return self::rec($line, 'apache_error', $w($m[6], $mo, $m[2], $m[3], $m[4], $m[5]), self::levelOf($m[8]), $tag.$m[9]);
        }
        if (preg_match(self::RX['fpm_slowlog'], $text, $m)) {
            $mo = self::MONTHS[$m[2]] ?? null;
            if (! $mo) {
                return null;
            }

            return self::rec($line, 'fpm_slowlog', $w($m[3], $mo, $m[1], $m[4], $m[5], $m[6]), 'warn', 'pool '.$m[7].' pid '.$m[8]);
        }
        if (preg_match(self::RX['php_fpm'], $text, $m)) {
            $mo = self::MONTHS[$m[2]] ?? null;
            if (! $mo) {
                return null;
            }

            return self::rec($line, 'php_fpm', $w($m[3], $mo, $m[1], $m[4], $m[5], $m[6]), self::levelOf($m[7]), $m[7].': '.$m[8]);
        }
        if (preg_match(self::RX['php_error'], $text, $m)) {
            $mo = self::MONTHS[$m[2]] ?? null;
            if (! $mo) {
                return null;
            }
            $level = preg_match('/^PHP ([A-Za-z ]+?):/', $m[8], $lv) ? self::levelOf($lv[1]) : self::levelOf(substr($m[8], 0, 40));

            return self::rec($line, 'php_error', $w($m[3], $mo, $m[1], $m[4], $m[5], $m[6]), $level, $m[8], null, $m[7] !== '' ? $m[7] : null);
        }
        if (preg_match(self::RX['iso'], $text, $m)) {
            $z = trim($m[7]);
            $off = null;
            if ($z === 'Z' || $z === 'UTC') {
                $off = 0;
            } elseif ($z !== '') {
                $off = ($z[0] === '-' ? -1 : 1) * ((int) substr($z, 1, 2) * 60 + (int) substr($z, -2));
            }
            $level = preg_match('/^\S*?\b(emerg|alert|critical|crit|error|err|warning|warn|notice|info|debug)\b/i', $m[8], $lv) ? self::levelOf($lv[1]) : 'info';

            return self::rec($line, 'iso', $w($m[1], $m[2], $m[3], $m[4], $m[5], $m[6]), $level, $m[8], $off);
        }

        return null;
    }

    /** Stable redaction tokens: the first IP seen becomes [ip-1] everywhere, so entries still correlate. */
    private function redact(string $s): string
    {
        $token = function (array $m): string {
            return $this->ips[$m[0]] ??= '[ip-'.(count($this->ips) + 1).']';
        };
        $s = (string) preg_replace('/(?<![A-Za-z0-9._%+-])[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '[email]', $s);
        $s = (string) preg_replace('/([?&;][^=&\s"]*(?:token|key|pass|secret|auth|session|nonce|sig|code)[^=&\s"]*=)[^&\s"]*/i', '$1[redacted]', $s);
        $s = (string) preg_replace_callback(self::IPV4, $token, $s);

        return (string) preg_replace_callback(self::IPV6, $token, $s);
    }

    /** Message shape with volatile parts removed, used to merge repeats. */
    private static function signature(string $format, string $body): string
    {
        $core = match ($format) {
            'nginx_error' => preg_replace('/, client: .*$/', '', $body),
            'fpm_slowlog' => preg_replace('/; script .*$/', '', (string) preg_replace('/; (script .*|\d+ frames?)$/', '', $body)),
            default => $body,
        };

        return $format.'|'.preg_replace(['/\[ip-\d+\]/', '/0x[0-9a-fA-F]+/', '/\d+(\.\d+)?/', '/\?[^\s"]*/'], ['<ip>', '<hex>', '<n>', '?<q>'], (string) $core);
    }

    /** @param Record $r */
    private static function bodyOf(array $r): string
    {
        if ($r['format'] === 'fpm_slowlog') {
            $frames = array_values(array_filter($r['cont'], fn ($c) => (bool) preg_match('/^\[0x[0-9a-fA-F]+\]/', $c)));
            $script = null;
            foreach ($r['cont'] as $c) {
                if (str_starts_with($c, 'script_filename = ')) {
                    $script = trim(substr($c, 18));
                    break;
                }
            }
            $top = isset($frames[0]) ? trim((string) preg_replace('/^\[0x[0-9a-fA-F]+\]\s*/', '', $frames[0])) : null;
            $pool = preg_match('/^pool (\S+)/', $r['text'], $pm) ? $pm[1] : 'unknown';
            $n = count($frames);

            return 'Slow request in pool '.$pool.': '.($top ? 'top frame '.$top : 'no stack captured')
                .($script ? '; script '.$script : '').'; '.$n.' frame'.($n === 1 ? '' : 's');
        }
        $extra = '';
        if ($r['cont']) {
            $stack = null;
            foreach ($r['cont'] as $c) {
                if (preg_match('/^#0 /', $c)) {
                    $stack = $c;
                    break;
                }
            }
            $n = count($r['cont']);
            $extra = ($stack !== null ? '; stack #0 '.trim(substr($stack, 3)) : '').' (+'.$n.' line'.($n === 1 ? '' : 's').')';
        }

        return trim($r['text']).$extra;
    }

    /**
     * @param  Options  $opts
     * @return array{entries: list<Entry>, unparsed: list<array{line: int, text: string}>, warnings: list<array{code: string, line: int, message: string}>, stats: array<string, mixed>}
     */
    private function run(string $input, array $opts): array
    {
        $zoneOpt = $opts['assumeZone'];
        if (! Time::isZone($zoneOpt)) {
            throw new InvalidArgumentException('Unknown time zone: '.$zoneOpt);
        }
        $redact = $opts['redact'] ?? true;
        $collapse = $opts['collapseSeconds'] ?? 300;
        $maxEntries = $opts['maxEntries'] ?? self::MAX_ENTRIES;
        $warnings = [];
        $warningsTotal = 0;
        $firstDroppedWarningLine = null;
        $warn = function (string $code, int $line, string $message) use (&$warnings, &$warningsTotal, &$firstDroppedWarningLine): void {
            $warningsTotal++;
            if (count($warnings) < self::MAX_WARNINGS - 1) {
                $warnings[] = ['code' => $code, 'line' => $line, 'message' => $message];
            } elseif ($firstDroppedWarningLine === null) {
                $firstDroppedWarningLine = $line;
            }
        };
        $formats = array_fill_keys(self::FORMATS, 0);
        /** @var list<array{line: int, text: string}> $unparsed */
        $unparsed = [];
        $unparsedTotal = 0;
        $addUnparsed = function (int $line, string $text) use (&$unparsed, &$unparsedTotal): void {
            $unparsedTotal++;
            if (count($unparsed) < self::MAX_UNPARSED) {
                $unparsed[] = ['line' => $line, 'text' => $text];
            }
        };

        /** @var list<Record> $records */
        $records = [];
        $lines = $continuation = $noMatch = $firstNoMatch = 0;
        $current = null;

        $input = (string) mb_convert_encoding($input, 'UTF-8', 'UTF-8');
        foreach (explode("\n", (string) preg_replace('/^\xEF\xBB\xBF/', '', $input)) as $i => $raw) {
            $n = $i + 1;
            $text = (string) preg_replace('/\r$/', '', $raw);
            if (trim($text) === '') {
                continue;
            }
            $lines++;
            if (mb_strlen($text) > self::MAX_LINE_LENGTH) {
                $addUnparsed($n, mb_substr($text, 0, 200).'...');
                $warn('line_too_long', $n, "Line $n: longer than ".self::MAX_LINE_LENGTH.' characters; skipped.');
                $current = null;

                continue;
            }
            $head = self::readHeader($text, $n);
            if ($head === false) {
                $addUnparsed($n, $text);
                $warn('invalid_date', $n, "Line $n: the date does not exist; line skipped.");
                $current = null;

                continue;
            }
            if ($head !== null) {
                $records[] = $head;
                $formats[$head['format']]++;
                $current = array_key_last($records);

                continue;
            }
            if ($current !== null && preg_match(self::CONTINUATION, $text)) {
                $records[$current]['cont'][] = $text;
                $records[$current]['lineEnd'] = $n;
                $continuation++;

                continue;
            }
            $addUnparsed($n, $text);
            if (! $noMatch++) {
                $firstNoMatch = $n;
            }
            $current = null;
        }
        if ($noMatch) {
            $warn('unparsed', $firstNoMatch, "$noMatch line".($noMatch === 1 ? '' : 's')." matched no known format (first: line $firstNoMatch).");
        }

        // Resolve times in line order so a DST fall-back can be settled by the line before it.
        $lastT = [];
        $assumed = $firstAssumed = $skipped = 0;
        $mismatchWarned = false;
        $built = [];
        foreach ($records as $r) {
            $notes = [];
            if ($r['offset'] !== null) {
                $basis = 'offset';
                $zone = Time::formatOffset($r['offset']);
                $w = $r['wall'];
                $t = Time::utcTimestamp($w) - $r['offset'] * 60;
                $expected = Time::offsetMinutes($t, $zoneOpt);
                if (! $mismatchWarned && $expected !== $r['offset']) {
                    $mismatchWarned = true;
                    $warn('zone_mismatch', $r['line'], "Line {$r['line']}: the log says UTC$zone, but $zoneOpt was UTC".Time::formatOffset($expected).' at that time. Check the zone used for lines without one.');
                }
            } else {
                $tz = $zoneOpt;
                $basis = 'assumed';
                if ($r['label'] !== null) {
                    $label = $r['label'] === 'GMT' ? 'UTC' : $r['label'];
                    if (Time::isZone($label)) {
                        $tz = $label;
                        $basis = 'zone_label';
                    } elseif (preg_match('/^[A-Z]{2,5}$/', $label)) {
                        $warn('ambiguous_zone', $r['line'], "Line {$r['line']}: \"$label\" is a zone abbreviation that can mean more than one zone; read as $zoneOpt.");
                    } else {
                        $warn('unknown_zone', $r['line'], "Line {$r['line']}: unknown zone \"$label\"; read as $zoneOpt.");
                    }
                }
                if ($basis === 'assumed') {
                    $assumed++;
                    $firstAssumed = $firstAssumed ?: $r['line'];
                    $notes[] = 'assumed_zone';
                }
                $zone = $tz;
                $res = Time::resolveWall($r['wall'], $tz);
                $t = $res['t'];
                if ($res['kind'] === 'ambiguous') {
                    $prev = $lastT[$r['format']] ?? null;
                    $later = null;
                    if ($prev !== null) {
                        foreach ($res['candidates'] as $c) {
                            if ($c >= $prev) {
                                $later = $c;
                                break;
                            }
                        }
                    }
                    $t = $later ?? $res['candidates'][0];
                    $notes[] = 'ambiguous_time';
                    $warn('ambiguous_time', $r['line'], "Line {$r['line']}: ".Time::wallString($r['wall'])." happens twice in $tz (DST ends); chose ".Time::toIso($t).', the '
                        .($t === $res['candidates'][0] ? 'earlier occurrence' : 'later occurrence, which keeps the log in order').'.');
                } elseif ($res['kind'] === 'gap') {
                    $notes[] = 'nonexistent_time';
                    $warn('nonexistent_time', $r['line'], "Line {$r['line']}: ".Time::wallString($r['wall'])." does not exist in $tz (DST starts); moved forward to ".Time::toIso($t).'.');
                }
            }
            $lastT[$r['format']] = $t;
            if ($r['format'] === 'access' && $r['level'] === 'info' && empty($opts['includeSuccess'])) {
                $skipped++;

                continue;
            }
            $body = self::bodyOf($r);
            if ($redact) {
                $body = $this->redact($body);
            }
            if (mb_strlen($body) > self::MAX_BODY) {
                $notes[] = 'truncated';
                $body = mb_substr($body, 0, self::MAX_BODY).'...';
            }
            $built[] = [
                'entry' => [
                    'line' => $r['line'], 'line_end' => $r['lineEnd'], 'format' => $r['format'], 'source' => self::FORMAT_LABELS[$r['format']],
                    'level' => $r['level'], 'occurred_at' => Time::toIso($t), 'last_occurred_at' => null, 'count' => 1,
                    'time_basis' => $basis, 'zone' => $zone, 'notes' => $notes, 'body' => $body,
                ],
                't' => $t, 'last' => $t, 'sig' => self::signature($r['format'], $body),
            ];
        }
        if ($assumed) {
            $warn('assumed_zone', $firstAssumed, "$assumed line".($assumed === 1 ? ' had no time zone and was' : 's had no time zone and were')." read as $zoneOpt (first: line $firstAssumed).");
        }

        usort($built, fn ($a, $b) => [$a['t'], $a['entry']['line']] <=> [$b['t'], $b['entry']['line']]);
        $merged = [];
        $open = [];
        $collapsed = 0;
        foreach ($built as $e) {
            $gi = $collapse > 0 ? ($open[$e['sig']] ?? null) : null;
            if ($gi !== null && $collapse >= $e['t'] - $merged[$gi]['last']) {
                $g = &$merged[$gi];
                $g['entry']['count']++;
                $g['last'] = $e['t'];
                $g['entry']['last_occurred_at'] = Time::toIso($e['t']);
                foreach ($e['entry']['notes'] as $note) {
                    if (! in_array($note, $g['entry']['notes'], true)) {
                        $g['entry']['notes'][] = $note;
                    }
                }
                unset($g);
                $collapsed++;

                continue;
            }
            $merged[] = $e;
            $open[$e['sig']] = array_key_last($merged);
        }

        if (! empty($opts['window'])) {
            $start = Time::parseIso($opts['window']['start']) - 86400;
            $end = $opts['window']['end'] ? Time::parseIso($opts['window']['end']) + 86400 : null;
            $outside = [];
            foreach ($merged as $k => $e) {
                if ($e['t'] < $start || ($end !== null && $e['t'] > $end)) {
                    $merged[$k]['entry']['notes'][] = 'outside_window';
                    $outside[] = $e['entry']['line'];
                }
            }
            if ($outside) {
                $c = count($outside);
                $warn('outside_window', $outside[0], "$c entr".($c === 1 ? 'y is' : 'ies are')." more than 24 h outside the incident window (first: line {$outside[0]}).");
            }
        }

        $entries = array_column($merged, 'entry');
        if (count($entries) > $maxEntries) {
            $warn('max_entries', $entries[$maxEntries]['line'], "Kept the first $maxEntries entries by time; ".(count($entries) - $maxEntries).' more were not imported.');
            $entries = array_slice($entries, 0, $maxEntries);
        }
        $suppressed = $warningsTotal - count($warnings);
        if ($suppressed > 0 && $firstDroppedWarningLine !== null) {
            $warnings[] = [
                'code' => 'warnings_truncated',
                'line' => $firstDroppedWarningLine,
                'message' => 'Suppressed '.$suppressed.' additional warning'.($suppressed === 1 ? '' : 's').' (first: line '.$firstDroppedWarningLine.').',
            ];
        }
        usort($warnings, fn ($a, $b) => [$a['line'], $a['code']] <=> [$b['line'], $b['code']]);

        return [
            'entries' => $entries,
            'unparsed' => $unparsed,
            'warnings' => $warnings,
            'stats' => [
                'lines' => $lines, 'records' => count($records), 'continuation' => $continuation, 'skipped_success' => $skipped,
                'unparsed' => $unparsedTotal, 'collapsed' => $collapsed, 'entries' => count($entries), 'formats' => $formats,
            ],
        ];
    }

    /**
     * One-line note stored with imported evidence so exports say how its time was read.
     *
     * @param  array{line: int, line_end: int, time_basis: string, zone: string, notes: list<string>}  $e
     */
    public static function timeNote(array $e): string
    {
        $parts = ['pasted line'.($e['line_end'] > $e['line'] ? "s {$e['line']}-{$e['line_end']}" : " {$e['line']}")];
        $parts[] = match ($e['time_basis']) {
            'offset' => "offset UTC{$e['zone']} from log",
            'zone_label' => "zone {$e['zone']} from log",
            default => "zone assumed {$e['zone']}",
        };
        if (in_array('ambiguous_time', $e['notes'], true)) {
            $parts[] = 'ambiguous DST time';
        }
        if (in_array('nonexistent_time', $e['notes'], true)) {
            $parts[] = 'nonexistent DST time moved forward';
        }

        return implode(', ', $parts);
    }
}
