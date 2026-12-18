<?php

namespace Tests\Unit\Models;

use App\Models\Mailcow\SchemaVersion;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * mailcow names a schema `DDMMYYYY_HHMM`. The features of 2026-11 stay in every later schema, so
 * they are recognised by "this schema or a later one", not by one exact version: with the exact
 * comparison the API treated mailcow 2026-12 as older than 2026-11.
 */
class SchemaVersionTest extends TestCase
{
    /**
     * @return array<string, array{string|null, bool}>
     */
    public static function versions(): array
    {
        return [
            '2026-09/10' => ['18082026_1200', false],
            '2026-11' => ['02112026_1600', true],
            '2026-12' => ['16122026_1435', true],
            'a later year, earlier in the calendar' => ['05012027_0900', true],
            'the last minute before 2026-11' => ['02112026_1559', false],
            'malformed' => ['2026-11', false],
            'missing' => [null, false],
        ];
    }

    #[DataProvider('versions')]
    public function test_the_features_of_2026_11_belong_to_that_schema_and_every_later_one(?string $version, bool $expected): void
    {
        if ($version === null) {
            DB::table('versions')->where('application', 'db_schema')->delete();
        } else {
            DB::table('versions')->where('application', 'db_schema')->update(['version' => $version]);
        }

        $this->assertSame($expected, SchemaVersion::hasNovember2026Features());
    }

    public function test_a_malformed_version_to_compare_with_is_never_reached(): void
    {
        $this->assertFalse(SchemaVersion::isAtLeast('newest'));
    }
}
