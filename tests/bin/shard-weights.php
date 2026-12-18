<?php

use Tests\Support\SuiteSharding;

/*
 * Writes tests/shard-weights.json, the seconds each test file took, from a JUnit log of a run of
 * the whole suite. The split of the suite into CI's parts uses it (tests/Support/SuiteSharding.php),
 * so that the parts take about equally long.
 *
 *   vendor/bin/phpunit --log-junit build/junit.xml
 *   php tests/bin/shard-weights.php build/junit.xml
 *
 * Refresh it when one part of CI's test jobs takes much longer than the others. The machine does
 * not matter: only the proportions are used. A test file without a recorded time is weighted by
 * its size.
 */

$root = dirname(__DIR__, 2);
$log = $_SERVER['argv'][1] ?? '';

if (! is_file($log)) {
    fwrite(STDERR, "usage: php tests/bin/shard-weights.php <junit.xml>\n");
    exit(64);
}

require $root.'/tests/Support/SuiteSharding.php';

$xml = simplexml_load_file($log);
if ($xml === false) {
    fwrite(STDERR, "shard weights: {$log} is not XML\n");
    exit(2);
}

$known = array_flip(SuiteSharding::files($root));
$seconds = [];

foreach ($xml->xpath('//testcase') ?: [] as $case) {
    $file = (string) $case['file'];
    // The log names the files as the run saw them; keep what follows the tests directory.
    $position = strpos($file, '/tests/');
    $file = $position === false ? $file : substr($file, $position + 1);

    if (isset($known[$file])) {
        $seconds[$file] = ($seconds[$file] ?? 0.0) + (float) $case['time'];
    }
}

if ($seconds === []) {
    fwrite(STDERR, "shard weights: {$log} names no test file of this suite\n");
    exit(2);
}

ksort($seconds, SORT_STRING);
$seconds = array_map(fn (float $time): float => max(0.1, round($time, 1)), $seconds);

file_put_contents(
    $root.'/'.SuiteSharding::WEIGHTS,
    json_encode(['seconds' => $seconds], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
);

printf("%d test files, %.1f minutes in all\n", count($seconds), array_sum($seconds) / 60);
