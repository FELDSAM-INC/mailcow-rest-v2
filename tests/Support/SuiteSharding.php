<?php

namespace Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The split of the test suite into parts that CI runs side by side (tests/bin/shard-phpunit.php).
 * It needs nothing but the checkout, so every job computes the same split.
 *
 * A file's weight is the time it took in a recorded run (tests/shard-weights.json, written by
 * tests/bin/shard-weights.php). Size alone is a poor guide: one authorization matrix of 30 KiB
 * runs for five minutes. A file without a recorded time, a new one, is weighted by its size at
 * the average pace of the recorded files.
 */
final class SuiteSharding
{
    /** Seconds per test file of a recorded run, relative to the repository root. */
    public const WEIGHTS = 'tests/shard-weights.json';

    /** The directories of phpunit.xml's test suites. */
    public const DIRECTORIES = ['tests/Unit', 'tests/Feature', 'tests/Integration'];

    /**
     * @return list<string> paths relative to the repository root, in a stable order
     */
    public static function files(string $root): array
    {
        $files = [];

        foreach (self::DIRECTORIES as $directory) {
            if (! is_dir("{$root}/{$directory}")) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$directory}", FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->isFile() && str_ends_with($file->getFilename(), 'Test.php')) {
                    $files[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }

        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * @return array<string, int> weight of every test file, in milliseconds of expected run time
     */
    public static function weights(string $root): array
    {
        $recorded = [];
        if (is_file("{$root}/".self::WEIGHTS)) {
            $data = json_decode((string) file_get_contents("{$root}/".self::WEIGHTS), true);
            $recorded = is_array($data) && is_array($data['seconds'] ?? null) ? $data['seconds'] : [];
        }

        $sizes = [];
        foreach (self::files($root) as $file) {
            $sizes[$file] = max(1, (int) filesize("{$root}/{$file}"));
        }

        $seconds = 0.0;
        $bytes = 0;
        foreach ($sizes as $file => $size) {
            if (is_int($recorded[$file] ?? null) || is_float($recorded[$file] ?? null)) {
                $seconds += (float) $recorded[$file];
                $bytes += $size;
            }
        }
        // Without any recorded time every file is weighted by its size alone.
        $pace = $bytes > 0 && $seconds > 0 ? $seconds / $bytes : 0.001;

        $weights = [];
        foreach ($sizes as $file => $size) {
            $time = is_int($recorded[$file] ?? null) || is_float($recorded[$file] ?? null) ? (float) $recorded[$file] : $size * $pace;
            $weights[$file] = max(1, (int) round($time * 1000));
        }

        return $weights;
    }

    /**
     * @return list<list<string>> one list of files per part
     */
    public static function parts(string $root, int $parts): array
    {
        $weights = self::weights($root);

        // Heaviest first, ties by name, so that the order never depends on the file system.
        uksort($weights, fn (string $a, string $b): int => [$weights[$b], $a] <=> [$weights[$a], $b]);

        $split = array_fill(0, $parts, []);
        $totals = array_fill(0, $parts, 0);

        foreach ($weights as $file => $weight) {
            $lightest = array_search(min($totals), $totals, true);
            $split[$lightest][] = $file;
            $totals[$lightest] += $weight;
        }

        foreach ($split as &$files) {
            sort($files, SORT_STRING);
        }

        return $split;
    }

    /**
     * @return list<string>
     */
    public static function part(string $root, int $part, int $parts): array
    {
        return self::parts($root, $parts)[$part - 1];
    }
}
