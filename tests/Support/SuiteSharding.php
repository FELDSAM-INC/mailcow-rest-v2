<?php

namespace Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The split of the test suite into parts that CI runs side by side (tests/bin/shard-phpunit.php).
 * It needs nothing but the files, so every job computes the same split.
 */
final class SuiteSharding
{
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
     * @return list<list<string>> one list of files per part
     */
    public static function parts(string $root, int $parts): array
    {
        $sizes = [];
        foreach (self::files($root) as $file) {
            $sizes[$file] = (int) filesize("{$root}/{$file}");
        }

        // Largest first, ties by name, so that the order never depends on the file system.
        uksort($sizes, fn (string $a, string $b): int => [$sizes[$b], $a] <=> [$sizes[$a], $b]);

        $split = array_fill(0, $parts, []);
        $weights = array_fill(0, $parts, 0);

        foreach ($sizes as $file => $size) {
            $lightest = array_search(min($weights), $weights, true);
            $split[$lightest][] = $file;
            $weights[$lightest] += $size;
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
