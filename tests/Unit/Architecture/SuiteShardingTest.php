<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SuiteSharding;

/**
 * CI runs the suite as several jobs side by side (tests/bin/shard-phpunit.php). A test file that
 * fell out of the split would never run there, and nobody would notice.
 */
class SuiteShardingTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function splits(): array
    {
        return ['one part' => [1], 'four parts' => [4], 'seven parts' => [7]];
    }

    #[DataProvider('splits')]
    public function test_every_test_file_belongs_to_exactly_one_part(int $parts): void
    {
        $split = SuiteSharding::parts(self::root(), $parts);
        $assigned = array_merge(...$split);
        sort($assigned, SORT_STRING);

        $this->assertCount($parts, $split);
        $this->assertSame(SuiteSharding::files(self::root()), $assigned);
        $this->assertSame($split, SuiteSharding::parts(self::root(), $parts), 'The split must be the same on every run.');
    }

    public function test_the_split_covers_the_suites_of_the_configuration(): void
    {
        $configuration = simplexml_load_file(self::root().'/phpunit.xml');
        $directories = array_map('strval', $configuration->xpath('//testsuites/testsuite/directory') ?: []);
        sort($directories, SORT_STRING);
        $expected = SuiteSharding::DIRECTORIES;
        sort($expected, SORT_STRING);

        $this->assertSame($expected, $directories);
        $this->assertContains('tests/Unit/Architecture/SuiteShardingTest.php', SuiteSharding::files(self::root()));
    }

    public function test_the_parts_are_close_in_size(): void
    {
        $weights = array_map(
            fn (array $files): int => array_sum(array_map(fn (string $file): int => (int) filesize(self::root().'/'.$file), $files)),
            SuiteSharding::parts(self::root(), 4),
        );

        $this->assertLessThan(1.1, max($weights) / min($weights));
    }
}
