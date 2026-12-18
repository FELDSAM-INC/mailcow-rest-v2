<?php

namespace Tests\Feature\ServiceSettings;

use App\Auth\Role;
use App\Services\ServiceSettings\ServiceSettingsRepository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Tests\Support\ServiceSettings\ServiceSettingsFixtures;
use Tests\Support\Settings\SecretScan;
use Tests\TestCase;

/**
 * Feature 015: secrets and access data of a service are write-only. A value that was sent, valid
 * or not, appears in no response, no problem (`detail`, `errors`), no audit record, no line of the
 * log and none of the API's own tables, whatever the outcome: success, every validation failure, a
 * refused caller, an outdated version, a service that does not answer, a database error. It is
 * stored in mailcow's table `service_settings` and nowhere else. Tests\TestCase also checks every
 * response of the whole suite for the two markers (Tests\Support\Settings\SecretScan).
 */
class ServiceSettingsSecretScanTest extends TestCase
{
    use ServiceSettingsFixtures;

    private const URI = '/api/v2/settings/services/acme';

    public function test_no_outcome_leaves_a_sent_secret_anywhere_also_for_invalid_and_malformed_requests(): void
    {
        $this->requireServiceSettings();
        $this->assertContains(self::MARKER_SECRET, SecretScan::PASSPHRASES);
        $this->assertContains(self::MARKER_CREDENTIAL, SecretScan::PASSPHRASES);

        $log = storage_path('logs/testing.log');
        $offset = is_file($log) ? (int) filesize($log) : 0;
        $this->mailcow()->domain('example.org');
        $this->mailcow()->admin('admin', 'Passw0rd!', 'SSHA256');
        $this->acmeRunning();
        $secret = self::MARKER_SECRET;
        $credential = self::MARKER_CREDENTIAL;
        $valid = ['values' => ['ACME_EAB_HMAC_KEY' => $secret, 'ACME_DNS_PROVIDER' => 'dns_cf', 'ACME_DNS_CREDENTIALS' => [['name' => 'CF_Token', 'value' => $credential], ['name' => 'CF_Email', 'value' => $credential]]]];
        $bodies = [];
        $keep = function ($response) use (&$bodies): void {
            $bodies[] = (string) $response->baseResponse->getContent().json_encode($response->baseResponse->headers->all());
        };

        // Refused callers.
        $keep($this->patchMerge(self::URI, $valid)->assertUnauthorized());
        $keep($this->send('PATCH', self::URI, $valid, $this->adminKey('readOnly'))->assertForbidden());
        $this->asDomainAdmin(['example.org']);
        $keep($this->send('PATCH', self::URI, $valid)->assertForbidden());
        $this->forgetCookies();
        $this->signInAs('admin', Role::Admin);
        $keep($this->patchMerge(self::URI, $valid, ['X-CSRF-Token' => 'wrong'])->assertForbidden());

        // Success, reads, an outdated version, an unknown service.
        $keep($this->send('PATCH', self::URI, $valid)->assertOk());
        $this->assertSame($secret, $this->stored()['ACME_EAB_HMAC_KEY']);
        $keep($this->getJson(self::URI)->assertOk());
        $keep($this->getJson(self::URI.'/status')->assertOk());
        $keep($this->getJson('/api/v2/settings/services')->assertOk());
        $keep($this->send('PATCH', self::URI, $valid, ['If-Match' => '"outdated"'])->assertStatus(412));
        $keep($this->send('PATCH', '/api/v2/settings/services/unknown', $valid)->assertNotFound());

        // Every way a sent value can be invalid.
        $this->withoutRequestValidation();

        foreach ([
            ['ACME_EAB_HMAC_KEY' => $secret.' with spaces'],
            ['ACME_EAB_HMAC_KEY' => $secret.str_repeat('x', 600)],
            ['ACME_EAB_HMAC_KEY' => $secret."\nSECOND=line"],
            ['ACME_EAB_HMAC_KEY' => [$secret]],
            ['ACME_EAB_HMAC_KEY' => ['nested' => $secret]],
            // A secret in the place of a name: names of another form than a setting's are not repeated.
            [$secret => 'x', 'lower_case' => $secret],
            ['ACME_DNS_CREDENTIALS' => $credential],
            ['ACME_DNS_CREDENTIALS' => [['name' => 'CF_Token', 'value' => $credential.' space']]],
            ['ACME_DNS_CREDENTIALS' => [['name' => 'CF_Token', 'value' => $credential], ['name' => 'CF_Token', 'value' => $credential]]],
            ['ACME_DNS_CREDENTIALS' => [['name' => 'Not_A_Field', 'value' => $credential]]],
            ['ACME_DNS_CREDENTIALS' => [['name' => $credential, 'value' => $credential]]],
            ['ACME_DNS_CREDENTIALS' => [['name' => 'CF_Token', 'value' => $credential, $credential => $credential]]],
            ['ACME_DNS_CREDENTIALS' => [['name' => 'CF_Email', 'value' => '-'.$credential]]],
            ['ACME_DNS_CREDENTIALS' => [[$credential], $credential, ['name' => 'CF_Token', 'value' => [$credential]]]],
            ['ACME_DNS_PROVIDER' => null, 'ACME_DNS_CREDENTIALS' => [['name' => 'CF_Token', 'value' => $credential]]],
            ['ACME_DNS_PROVIDER' => $credential],
            ['ADDITIONAL_SAN' => [$secret.' host']],
            ['DIRECTORY_URL' => 'https://user:'.$secret.'@acme.example.org/ dir'],
            ['ACME_ACCOUNT_EMAIL' => $secret],
            ['ACME_CA_CERT' => $secret],
            ['AUTODISCOVER_SAN' => $secret],
        ] as $values) {
            $response = $this->send('PATCH', self::URI, ['values' => $values])->assertStatus(422);
            $keep($response);
        }

        $keep($this->send('PATCH', self::URI, ['values' => $valid['values'], $secret => $secret])->assertStatus(422));
        $server = $this->transformHeadersToServerVars(['Accept' => 'application/json', 'Content-Type' => 'application/merge-patch+json'] + $this->csrf());
        $keep($this->call('PATCH', self::URI, [], [], [], $server, '{"values": {"ACME_EAB_HMAC_KEY": "'.$secret.'"')->assertStatus(400));
        $keep($this->call('PATCH', self::URI, [], [], [], ['CONTENT_TYPE' => 'text/plain'] + $server, (string) json_encode($valid))->assertStatus(415));
        $keep($this->postJson(self::URI.'/job-runs', $valid, $this->csrf()));

        // The service does not answer, answers with an error, or the answer is slow.
        foreach (['unreachable', 'timeout', 'danger:reload failed'] as $mode) {
            $this->dockerApi()->failNext('pm.reload', $mode);
            $this->dockerApi()->failNext('pm.status', $mode);
            $keep($this->send('PATCH', self::URI, $valid)->assertOk());
        }

        // The database refuses the write: Laravel's exception carries the SQL and its bindings.
        $query = new QueryException('mysql', 'insert into `service_settings` (`service`, `name`, `value`) values (?, ?, ?)', ['acme', 'ACME_EAB_HMAC_KEY', $secret], new RuntimeException('SQLSTATE[HY000]: rejected value '.$secret));
        $failing = Mockery::mock(ServiceSettingsRepository::class)->makePartial();
        $failing->shouldReceive('write')->andThrow($query);
        $this->app->instance(ServiceSettingsRepository::class, $failing);
        $keep($this->send('PATCH', self::URI, ['values' => ['ACME_EAB_HMAC_KEY' => $secret.'2']])->assertStatus(500));

        $all = implode("\n", $bodies);
        $this->assertNull(SecretScan::find($all), 'responses');
        $logged = is_file($log) ? (string) file_get_contents($log, false, null, $offset) : '';
        $this->assertStringContainsString('Database query failed.', $logged, 'the database error was logged');
        $this->assertNull(SecretScan::find($logged), 'log');
        $audit = (string) json_encode(DB::table('restv2_audit_events')->get(), JSON_UNESCAPED_UNICODE);
        $this->assertNull(SecretScan::find($audit), 'audit log');
        $this->assertNull(SecretScan::find($this->apiTables()), 'API tables');
        $this->assertNull(SecretScan::find($this->redisDump()), 'Redis');

        // What the audit trail holds instead: the names.
        $success = $this->successesOf('serviceSettingsUpdate');
        $this->assertSame(['changed' => ['ACME_EAB_HMAC_KEY', 'ACME_DNS_PROVIDER', 'ACME_DNS_CREDENTIALS'], 'reset' => []], $success[0]->details);
        $this->assertGreaterThan(20, count($this->refusalsOf('serviceSettingsUpdate')));
    }

    private function redisDump(): string
    {
        $redis = $this->redis();
        $dump = '';

        foreach ((array) $redis->keys('*') as $key) {
            $dump .= $key."\n".(string) $redis->dump((string) $key)."\n";
        }

        return $dump;
    }

    private function apiTables(): string
    {
        $dump = '';

        foreach (DB::select("SELECT table_name AS name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'restv2\\_%'") as $table) {
            $dump .= json_encode(DB::table((string) $table->name)->get(), JSON_UNESCAPED_UNICODE)."\n";
        }

        return $dump;
    }
}
