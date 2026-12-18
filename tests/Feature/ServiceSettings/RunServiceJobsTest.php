<?php

namespace Tests\Feature\ServiceSettings;

use App\Audit\AuditEventType;
use App\Services\Audit\AuditLogger;
use Tests\Support\Audit\FailingAuditProbe;
use Tests\Support\Audit\FlakyAuditLogger;
use Tests\Support\ServiceSettings\ServiceSettingsFixtures;
use Tests\TestCase;

/**
 * Feature 015: `POST /settings/services/{service}/job-runs` (legacy "Check now"): the process
 * manager is asked to run all jobs of the service now. A process manager that does not answer
 * refuses the request (`service-container-unreachable`), an unreachable container service is a
 * temporary failure, and a timeout leaves the outcome unknown. Exactly one audit record is
 * written, also for refusals, and none of them carries a command.
 */
class RunServiceJobsTest extends TestCase
{
    use ServiceSettingsFixtures;

    private const URI = '/api/v2/settings/services/acme/job-runs';

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireServiceSettings();
        $this->asAdmin();
    }

    public function test_the_jobs_are_started_through_the_process_manager(): void
    {
        $this->acmeRunning();
        $now = $this->clock()->now()->format('Y-m-d\TH:i:s\Z');

        $this->send('POST', self::URI)->assertOk()->assertExactJson(['data' => ['service' => 'acme', 'acceptedAt' => $now]])->assertHeaderMissing('Audit-Recorded');

        $this->assertSame([['service' => 'acme-mailcow', 'task' => 'run', 'timeout' => null]], $this->dockerApi()->processManagerCalls());
        $records = $this->auditOf('serviceJobRun');
        $this->assertCount(1, $records);
        $this->assertSame(['success', 'service', 'acme', []], [$records[0]->outcome, $records[0]->target_type, $records[0]->target_id, $records[0]->details]);
    }

    public function test_a_read_write_key_of_an_administrator_may_start_the_jobs(): void
    {
        $this->acmeRunning();
        $this->forgetCookies();

        $this->send('POST', self::URI, null, $this->adminKey())->assertOk();

        $this->assertNotNull($this->successesOf('serviceJobRun')[0]->actor_api_key_id);
    }

    public function test_a_process_manager_that_does_not_answer_refuses_the_request(): void
    {
        $this->publish();
        $this->acmeStopped();

        $response = $this->send('POST', self::URI)->assertStatus(409);

        $this->assertSame([
            'type' => '/api/v2/problems/service-container-unreachable',
            'title' => 'Service container unreachable',
            'status' => 409,
            'detail' => 'The process manager of acme did not answer. Nothing was started.',
            'service' => 'acme',
            'container' => 'acme-mailcow',
        ], array_diff_key($response->json(), ['requestId' => 1]));

        $records = $this->refusalsOf('serviceJobRun');
        $this->assertCount(1, $records);
        $this->assertSame('serviceFailure', $records[0]->failure_reason);
        $this->assertSame(['serviceMessage' => 'No running container of acme-mailcow in compose project mailcowdockerized.'], $records[0]->details);
    }

    public function test_an_error_of_the_process_manager_is_recorded_and_never_shown(): void
    {
        $this->acmeRunning();
        $this->dockerApi()->failNext('pm.run', 'danger:unknown job x; token=abc');

        $response = $this->send('POST', self::URI)->assertStatus(409)->assertJsonPath('type', '/api/v2/problems/service-container-unreachable');

        $this->assertStringNotContainsString('unknown job', (string) $response->getContent());
        $this->assertSame('unknown job x; token=abc', $this->refusalsOf('serviceJobRun')[0]->details['serviceMessage']);
    }

    public function test_an_unreachable_container_service_is_a_temporary_failure(): void
    {
        $this->acmeRunning();
        $this->dockerApi()->failNext('pm.run', 'unreachable');

        $this->send('POST', self::URI)->assertStatus(503)->assertJsonPath('type', '/api/v2/problems/temporary-failure')->assertJsonPath('dependency', 'containerService')->assertHeader('Retry-After');

        $this->assertSame(['temporaryFailure'], array_column($this->refusalsOf('serviceJobRun'), 'failure_reason'));
        $this->assertSame([], $this->successesOf('serviceJobRun'));
    }

    public function test_a_timeout_leaves_the_outcome_unknown(): void
    {
        $this->acmeRunning();
        $this->dockerApi()->failNext('pm.run', 'timeout');

        $this->send('POST', self::URI)->assertStatus(504)->assertJsonPath('type', '/api/v2/problems/outcome-unknown')->assertJsonPath('step', 'jobRun');

        $records = $this->refusalsOf('serviceJobRun');
        $this->assertCount(1, $records);
        $this->assertSame(['outcomeUnknown', ['step' => 'jobRun']], [$records[0]->failure_reason, $records[0]->details]);
    }

    public function test_an_audit_log_that_cannot_be_written_refuses_before_anything_is_sent(): void
    {
        $this->acmeRunning();
        FailingAuditProbe::bind($this->app);

        $this->send('POST', self::URI)->assertStatus(503)->assertJsonPath('type', '/api/v2/problems/temporary-failure')->assertJsonPath('dependency', 'database');

        $this->assertSame([], $this->dockerApi()->processManagerCalls());
    }

    public function test_a_record_that_cannot_be_written_afterwards_is_reported(): void
    {
        $this->acmeRunning();
        $this->app->instance(AuditLogger::class, new FlakyAuditLogger(failingTypes: [AuditEventType::ServiceJobRun]));
        $this->sleeper()->advancing($this->clock());

        $this->send('POST', self::URI)->assertOk()->assertHeader('Audit-Recorded', 'false');

        $this->assertSame(['run'], array_column($this->dockerApi()->processManagerCalls(), 'task'));
    }

    public function test_an_unknown_service_is_not_found_and_nothing_is_sent(): void
    {
        $this->acmeRunning();

        foreach (['unknown', 'global', 'acme-mailcow', 'call'] as $service) {
            $this->send('POST', "/api/v2/settings/services/{$service}/job-runs")->assertNotFound();
        }

        $this->assertSame([], $this->dockerApi()->processManagerCalls());
        $this->assertSame(['notFound', 'notFound', 'notFound', 'notFound'], array_column($this->refusalsOf('serviceJobRun'), 'failure_reason'));
    }
}
