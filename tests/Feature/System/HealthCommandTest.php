<?php

namespace Tests\Feature\System;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * T101 (R24): `restv2:health --live` and `--ready`, the container health check (php-fpm speaks
 * only FastCGI), exit 0 when healthy and 1 when not.
 */
class HealthCommandTest extends TestCase
{
    public function test_liveness_and_readiness_when_healthy(): void
    {
        $this->artisan('restv2:health', ['--live' => true])->assertExitCode(0);
        $this->artisan('restv2:health', ['--ready' => true])->expectsOutputToContain('ready')->assertExitCode(0);
        // Readiness is the default.
        $this->artisan('restv2:health')->assertExitCode(0);
    }

    public function test_startup_refuses_the_pre_november_schema(): void
    {
        $this->artisan('restv2:health', ['--schema' => true])->assertSuccessful();
        DB::table('versions')->where('application', 'db_schema')->update(['version' => '18082026_1200']);
        $this->artisan('restv2:health', ['--schema' => true])->expectsOutputToContain('update mailcow')->assertFailed();
        $this->artisan('restv2:health', ['--ready' => true])->assertFailed();
    }

    public function test_a_schema_newer_than_this_release_asks_for_a_newer_api(): void
    {
        // mailcow was updated first: the remedy is a newer API, not another mailcow.
        DB::table('versions')->where('application', 'db_schema')->update(['version' => '05012027_0900']);

        $this->artisan('restv2:health', ['--schema' => true])->expectsOutputToContain('newer than this version supports')->assertFailed();
        $this->artisan('restv2:health', ['--ready' => true])->expectsOutputToContain('schema: failed')->assertFailed();
    }

    public function test_every_supported_schema_starts(): void
    {
        foreach (['02112026_1600', '16122026_1435'] as $version) {
            DB::table('versions')->where('application', 'db_schema')->update(['version' => $version]);
            $this->artisan('restv2:health', ['--schema' => true])->assertSuccessful();
        }
    }

    public function test_readiness_fails_with_the_failed_checks(): void
    {
        DB::table('versions')->where('application', 'db_schema')->update(['version' => '01012000_0000']);

        $this->artisan('restv2:health', ['--ready' => true])
            ->expectsOutputToContain('schema: failed')
            ->assertExitCode(1);
    }

    public function test_liveness_does_not_check_redis(): void
    {
        config(['database.redis.restv2.port' => 1]);
        $this->app->forgetInstance('redis');
        Redis::clearResolvedInstances();

        $this->artisan('restv2:health', ['--live' => true])->assertExitCode(0);
        $this->artisan('restv2:health', ['--ready' => true])->expectsOutputToContain('redis: failed')->assertExitCode(1);
    }
}
