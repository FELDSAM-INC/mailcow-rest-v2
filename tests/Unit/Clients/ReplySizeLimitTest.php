<?php

namespace Tests\Unit\Clients;

use App\Clients\Smtp\ReplySizeLimit;
use PHPUnit\Framework\TestCase;

class ReplySizeLimitTest extends TestCase
{
    public function test_the_byte_limit_is_inclusive_and_counts_across_lines(): void
    {
        $limit = new ReplySizeLimit;
        $line = str_repeat('x', 1024);
        for ($i = 0; $i < 64; $i++) {
            self::assertTrue($limit->accepts($line));
        }
        self::assertFalse($limit->accepts('x'));
    }

    public function test_short_lines_also_have_a_finite_budget(): void
    {
        $limit = new ReplySizeLimit;
        for ($i = 0; $i < 1024; $i++) {
            self::assertTrue($limit->accepts("x\n"));
        }
        self::assertFalse($limit->accepts("x\n"));
    }
}
