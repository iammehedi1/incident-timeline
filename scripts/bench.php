<?php

// Prints the median milliseconds LogImport::parse takes on the file given as the first argument.
require __DIR__.'/../vendor/autoload.php';

use App\Support\LogImport;

$text = (string) file_get_contents($argv[1] ?? '.tmp/bench.log');
$runs = [];
for ($r = 0; $r < 7; $r++) {
    $t0 = hrtime(true);
    LogImport::parse($text, ['assumeZone' => 'UTC']);
    $runs[] = (hrtime(true) - $t0) / 1e6;
}
sort($runs);
echo (int) round($runs[3]), "\n";
