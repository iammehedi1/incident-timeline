<?php

namespace Tests\Unit;

use App\Support\LogImport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Same corpus as tests/ts/golden.test.ts: the PHP and TypeScript parsers must agree exactly. */
class LogImportFixturesTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function fixtures(): iterable
    {
        foreach (glob(__DIR__.'/../fixtures/import/*', GLOB_ONLYDIR) ?: [] as $dir) {
            yield basename($dir) => [$dir];
        }
    }

    #[DataProvider('fixtures')]
    public function test_fixture_matches_expected_output(string $dir): void
    {
        $result = LogImport::parse((string) file_get_contents("$dir/input.log"), json_decode((string) file_get_contents("$dir/options.json"), true));
        // assertSame: same keys, same order, same types as the JSON the TypeScript parser wrote.
        $this->assertSame(json_decode((string) file_get_contents("$dir/expected.json"), true), $result);
    }

    public function test_unknown_assume_zone_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LogImport::parse('x', ['assumeZone' => 'CST']);
    }

    public function test_time_note_describes_how_the_time_was_read(): void
    {
        $this->assertSame('pasted lines 9-13, zone assumed America/Chicago, ambiguous DST time', LogImport::timeNote([
            'line' => 9, 'line_end' => 13, 'time_basis' => 'assumed', 'zone' => 'America/Chicago', 'notes' => ['assumed_zone', 'ambiguous_time'],
        ]));
        $this->assertSame('pasted line 2, offset UTC-06:00 from log', LogImport::timeNote([
            'line' => 2, 'line_end' => 2, 'time_basis' => 'offset', 'zone' => '-06:00', 'notes' => [],
        ]));
    }

    public function test_large_paste_is_capped_at_max_entries(): void
    {
        $lines = [];
        for ($i = 0; $i < 20000; $i++) {
            $lines[] = sprintf('2026/11/12 08:%02d:%02d [error] 1#1: *%d message %d', intdiv($i, 60) % 60, $i % 60, $i, $i);
        }
        $start = microtime(true);
        $r = LogImport::parse(implode("\n", $lines), ['assumeZone' => 'UTC', 'collapseSeconds' => 0]);
        $this->assertSame(20000, $r['stats']['records']);
        $this->assertCount(500, $r['entries']);
        $this->assertContains('max_entries', array_column($r['warnings'], 'code'));
        $this->assertLessThan(10, microtime(true) - $start);
    }

    public function test_invalid_utf8_input_is_replaced_so_the_result_is_json_encodable(): void
    {
        $result = LogImport::parse("2026/11/12 08:02:00 [error] 1#1: *1 bad \xFF\xFE byte\n", ['assumeZone' => 'UTC', 'collapseSeconds' => 0]);
        $this->assertCount(1, $result['entries']);
        $this->assertTrue(mb_check_encoding($result['entries'][0]['body'], 'UTF-8'));
        $this->assertNotFalse(json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function test_unparsed_lines_are_capped_but_counted(): void
    {
        $result = LogImport::parse(str_repeat("x\n", 1500), ['assumeZone' => 'UTC', 'collapseSeconds' => 0]);
        $this->assertCount(LogImport::MAX_UNPARSED, $result['unparsed']);
        $this->assertSame(1500, $result['stats']['unparsed']);
        $this->assertSame(1500, $result['stats']['lines']);
        $warnings = array_values(array_filter($result['warnings'], fn ($w) => $w['code'] === 'unparsed'));
        $this->assertSame('1500 lines matched no known format (first: line 1).', $warnings[0]['message']);
    }

    public function test_warnings_are_capped_with_a_summary(): void
    {
        $lines = [];
        for ($i = 0; $i < 2000; $i++) {
            $lines[] = '2026/02/30 10:00:00 [error] 1#1: *'.$i.' impossible date '.$i;
        }
        $result = LogImport::parse(implode("\n", $lines), ['assumeZone' => 'UTC', 'collapseSeconds' => 0]);
        $this->assertCount(LogImport::MAX_WARNINGS, $result['warnings']);
        $last = $result['warnings'][LogImport::MAX_WARNINGS - 1];
        $this->assertSame('warnings_truncated', $last['code']);
        $this->assertSame(1000, $last['line']);
        $this->assertSame('Suppressed 1001 additional warnings (first: line 1000).', $last['message']);
        $this->assertCount(LogImport::MAX_UNPARSED, $result['unparsed']);
        $this->assertSame(2000, $result['stats']['unparsed']);
    }
}
