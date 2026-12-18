<?php

use Tests\Support\SuiteSharding;

/*
 * Writes phpunit.shard.xml: phpunit.xml with only the test files of one part of the suite, so
 * that CI can run the suite as several jobs side by side (`composer test:shard`).
 *
 *   PHPUNIT_SHARD=2/4 php tests/bin/shard-phpunit.php
 *
 * Every job works out the same split from the checkout alone: the test files are sorted by size,
 * largest first, and each goes to the part that is lightest so far. Size stands in for run time,
 * which keeps the parts close in duration without a timing file to maintain. Every test file
 * belongs to exactly one part (tests/Unit/Architecture/SuiteShardingTest.php).
 */

$root = dirname(__DIR__, 2);

if (preg_match('/^([1-9]\d*)\/([1-9]\d*)$/', (string) getenv('PHPUNIT_SHARD'), $match) !== 1 || (int) $match[1] > (int) $match[2]) {
    fwrite(STDERR, "usage: PHPUNIT_SHARD=<part>/<parts> php tests/bin/shard-phpunit.php\n");
    exit(64);
}

require $root.'/tests/Support/SuiteSharding.php';

$files = SuiteSharding::part($root, (int) $match[1], (int) $match[2]);

$document = new DOMDocument;
$document->preserveWhiteSpace = false;
$document->formatOutput = true;
$document->load($root.'/phpunit.xml');

$suites = $document->getElementsByTagName('testsuites')->item(0);
while ($suites->firstChild !== null) {
    $suites->removeChild($suites->firstChild);
}

$suite = $document->createElement('testsuite');
$suite->setAttribute('name', "Part {$match[1]} of {$match[2]}");
foreach ($files as $file) {
    $suite->appendChild($document->createElement('file', $file));
}
$suites->appendChild($suite);

$document->save($root.'/phpunit.shard.xml');
fwrite(STDOUT, sprintf("part %d of %d: %d test files\n", $match[1], $match[2], count($files)));
