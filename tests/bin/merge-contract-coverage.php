<?php

/*
 * Joins the contract coverage reports of the parts of a split test run into
 * build/contract/coverage.json, for tests/bin/check-contract-coverage.php.
 *
 *   php tests/bin/merge-contract-coverage.php <report.json>...
 *
 * All parts must have run on the same schema version, and the number of reports must be the
 * number of parts, so that a missing part cannot pass as "not covered by anything".
 */

$root = dirname(__DIR__, 2);
// The command line is read from $_SERVER, which PHP's CLI always fills (see send-request-once.php).
$reports = array_slice($_SERVER['argv'], 1);
$expected = (int) (getenv('PHPUNIT_SHARDS') ?: 0);

if ($reports === [] || ($expected > 0 && count($reports) !== $expected)) {
    fwrite(STDERR, sprintf("contract coverage: %d reports given, %s expected\n", count($reports), $expected > 0 ? (string) $expected : 'at least one'));
    exit(2);
}

$operations = [];
$schema = null;

foreach ($reports as $path) {
    $report = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

    if (! is_array($report) || ! is_string($report['schemaVersion'] ?? null) || ! is_array($report['operations'] ?? null)) {
        fwrite(STDERR, "contract coverage: {$path} is not a coverage report\n");
        exit(2);
    }

    if ($schema !== null && $schema !== $report['schemaVersion']) {
        fwrite(STDERR, "contract coverage: the reports come from different schema versions ({$schema}, {$report['schemaVersion']})\n");
        exit(2);
    }

    $schema = $report['schemaVersion'];
    $operations = array_merge($operations, $report['operations']);
}

$operations = array_values(array_unique($operations));
sort($operations, SORT_STRING);

@mkdir($root.'/build/contract', 0777, true);
file_put_contents($root.'/build/contract/coverage.json', json_encode([
    'generatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
    'schemaVersion' => $schema,
    'operations' => $operations,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

fwrite(STDOUT, sprintf("contract coverage: joined %d reports, %d operations, schema %s\n", count($reports), count($operations), $schema));
