<?php

namespace Tests\Feature\ServiceSettings;

use Tests\Support\ServiceSettings\ServiceSettingsFixtures;
use Tests\TestCase;

/**
 * Feature 015: `GET /settings/services/{service}/status`: what mailcow-pm reports (Supervisor.py)
 * and, for acme, the output of its status command (acme-status.py), typed. Whatever the service
 * sends in another form is left out instead of failing the read; the status carries no value of a
 * setting.
 */
class ServiceStatusTest extends TestCase
{
    use ServiceSettingsFixtures;

    private const URI = '/api/v2/settings/services/acme/status';

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireServiceSettings();
        $this->asAdmin();
    }

    /**
     * The recorded answer of a mailcow 2026-12a installation (anonymised), presented.
     */
    public function test_the_status_of_a_running_acme_service(): void
    {
        $this->store(['ACME_EAB_HMAC_KEY' => self::MARKER_SECRET, 'ADDITIONAL_SAN' => 'smtp.example.org']);
        $this->acmeRunning();
        $now = $this->clock()->now()->format('Y-m-d\TH:i:s\Z');

        $response = $this->getJson(self::URI)->assertOk();

        $response->assertExactJson(['data' => [
            'service' => 'acme',
            'containerName' => 'acme-mailcow',
            'reachable' => true,
            'collectedAt' => $now,
            'startedAt' => '2026-12-18T10:33:20Z',
            'ready' => true,
            'settingsLoadedAt' => '2026-12-18T10:33:20Z',
            'settingsError' => null,
            'jobs' => [['name' => 'acme', 'state' => 'waiting', 'runs' => 1, 'lastStartedAt' => '2026-12-18T10:33:20Z', 'lastEndedAt' => '2026-12-18T10:33:23Z', 'lastExitCode' => 0, 'nextRunAt' => '2026-12-19T10:33:23Z']],
            'statusError' => null,
            'acme' => [
                'hostname' => 'mail.example.org',
                'skipLetsEncrypt' => false,
                'acmeServerUrl' => 'https://acme-v02.api.letsencrypt.org/directory',
                'keyType' => 'rsa',
                'certificates' => [
                    ['name' => 'mail.example.org', 'domains' => ['mail.example.org'], 'server' => true, 'certificates' => [
                        ['keyType' => 'rsa', 'notAfter' => '2027-01-22T15:16:05Z', 'renewAt' => '2026-12-23T15:16:06Z', 'issuer' => "C=US, O=Let's Encrypt, CN=YR2", 'acmeServerUrl' => 'https://acme-v02.api.letsencrypt.org/directory'],
                    ]],
                ],
                'tlsa' => ['host' => 'mail.example.org', 'records' => [], 'keys' => ['rsa' => '3 1 1 '.str_repeat('c1d2', 16), 'ecdsa' => '3 1 1 '.str_repeat('a1b2', 16)]],
                'caCertificates' => [],
                'dnsCredentials' => ['file' => [], 'interface' => []],
            ],
        ]]);
        $this->assertStringNotContainsString('smtp.example.org', (string) $response->getContent(), 'the status carries no value of a setting');
        $this->assertStringNotContainsString('admin@example.org', (string) $response->getContent());
        $this->assertSame([['service' => 'acme-mailcow', 'task' => 'status', 'timeout' => 30.0]], $this->dockerApi()->processManagerCalls());
    }

    /**
     * More than the recorded installation has: certificates per mail domain (`ENABLE_SSL_SNI`),
     * an ECDSA server certificate, a certificate from before the authority was recorded, and
     * published TLSA records. The entries have the form of the recorded ones.
     */
    public function test_several_certificate_folders_and_published_tlsa_records(): void
    {
        $this->acmeRunning();
        $status = self::acmeServiceStatus();
        $status['certificates'][0]['domains'] = ['mail.example.org', 'autodiscover.example.org', 'autoconfig.example.org'];
        $status['certificates'][0]['certificates'][0]['type'] = 'ECDSA';
        $status['certificates'][] = ['name' => 'example.net', 'domains' => ['autodiscover.example.net'], 'server' => false, 'certificates' => [
            ['type' => 'RSA', 'not_after' => 1803000000, 'issuer' => "C=US, O=Let's Encrypt, CN=R12", 'renew_at' => 1800408000, 'acme_server' => null],
        ]];
        $status['certificates'][] = ['name' => 'unreadable.example', 'domains' => [], 'server' => false, 'certificates' => []];
        $status['key_type'] = 'ecdsa';
        $status['tlsa']['records'] = [$status['tlsa']['keys']['ecdsa']];
        $this->dockerApi()->withProcessManager('acme-mailcow', 'status', fn (): array => $this->pmStatus(['service_status' => $status]));

        $this->getJson(self::URI)->assertOk()
            ->assertJsonPath('data.acme.keyType', 'ecdsa')
            ->assertJsonPath('data.acme.certificates.0.domains', ['mail.example.org', 'autodiscover.example.org', 'autoconfig.example.org'])
            ->assertJsonPath('data.acme.certificates.0.certificates.0.keyType', 'ecdsa')
            ->assertJsonPath('data.acme.certificates.1', ['name' => 'example.net', 'domains' => ['autodiscover.example.net'], 'server' => false, 'certificates' => [
                ['keyType' => 'rsa', 'notAfter' => '2027-02-19T01:20:00Z', 'renewAt' => '2027-01-20T01:20:00Z', 'issuer' => "C=US, O=Let's Encrypt, CN=R12", 'acmeServerUrl' => null],
            ]])
            ->assertJsonPath('data.acme.certificates.2', ['name' => 'unreadable.example', 'domains' => [], 'server' => false, 'certificates' => []])
            ->assertJsonPath('data.acme.tlsa.records', ['3 1 1 '.str_repeat('a1b2', 16)]);
    }

    public function test_a_service_that_does_not_answer_has_an_empty_status(): void
    {
        $this->publish();
        $now = $this->clock()->now()->format('Y-m-d\TH:i:s\Z');

        foreach (['stopped', 'unreachable', 'timeout', 'danger:mailcow-pm: no such file'] as $mode) {
            $mode === 'stopped' ? $this->acmeStopped() : $this->dockerApi()->failNext('pm.status', $mode);

            $this->getJson(self::URI)->assertOk()->assertExactJson(['data' => [
                'service' => 'acme', 'containerName' => 'acme-mailcow', 'reachable' => false, 'collectedAt' => $now, 'startedAt' => null, 'ready' => null,
                'settingsLoadedAt' => null, 'settingsError' => null, 'jobs' => [], 'statusError' => null, 'acme' => null,
            ]]);
        }
    }

    public function test_job_states_settings_errors_and_a_failed_status_command(): void
    {
        $this->acmeRunning();
        $this->dockerApi()->withProcessManager('acme-mailcow', 'status', fn (): array => $this->pmStatus([
            'ready' => false,
            'settings_loaded' => null,
            'settings_error' => 'values of another form ignored: ACME_KEY_TYPE, DIRECTORY_URL',
            'jobs' => [
                'zz-second' => ['state' => 'idle', 'runs' => 0, 'last_start' => null, 'last_end' => null, 'last_exit' => null, 'next_run' => null],
                'acme' => ['state' => 'running', 'runs' => 3, 'last_start' => 1797590100, 'last_end' => 1797590040, 'last_exit' => 3, 'next_run' => null],
            ],
            'service_status' => ['error' => 'timeout'],
        ]));

        $this->getJson(self::URI)->assertOk()
            ->assertJsonPath('data.reachable', true)
            ->assertJsonPath('data.ready', false)
            ->assertJsonPath('data.settingsLoadedAt', null)
            ->assertJsonPath('data.settingsError', 'values of another form ignored: ACME_KEY_TYPE, DIRECTORY_URL')
            ->assertJsonPath('data.jobs.*.name', ['acme', 'zz-second'])
            ->assertJsonPath('data.jobs.0', ['name' => 'acme', 'state' => 'running', 'runs' => 3, 'lastStartedAt' => '2026-12-18T10:35:00Z', 'lastEndedAt' => '2026-12-18T10:34:00Z', 'lastExitCode' => 3, 'nextRunAt' => null])
            ->assertJsonPath('data.jobs.1.state', 'idle')
            ->assertJsonPath('data.statusError', 'timeout')
            ->assertJsonPath('data.acme', null);
    }

    public function test_ca_certificates_dns_names_and_skipped_certificates(): void
    {
        $this->acmeRunning();
        $status = self::acmeServiceStatus();
        $status['skip_lets_encrypt'] = 'Y';
        $status['key_type'] = 'rsa';
        $status['ca_certificates'] = [['subject' => 'O=Example, CN=Example Root CA', 'not_after' => 1900000000, 'source' => 'ui'], ['subject' => null, 'not_after' => null, 'source' => 'file']];
        $status['dns_credentials'] = ['file' => [], 'ui' => ['CF_Token', 'CF_Email']];
        $status['tlsa'] = ['host' => 'mail.example.org', 'records' => [], 'keys' => ['rsa' => '3 1 1 '.str_repeat('cd', 32)]];
        $this->dockerApi()->withProcessManager('acme-mailcow', 'status', fn (): array => $this->pmStatus(['service_status' => $status]));

        $this->getJson(self::URI)->assertOk()
            ->assertJsonPath('data.acme.skipLetsEncrypt', true)
            ->assertJsonPath('data.acme.keyType', 'rsa')
            ->assertJsonPath('data.acme.caCertificates', [
                ['subject' => 'O=Example, CN=Example Root CA', 'notAfter' => '2030-03-17T17:46:40Z', 'source' => 'interface'],
                ['subject' => null, 'notAfter' => null, 'source' => 'file'],
            ])
            ->assertJsonPath('data.acme.dnsCredentials', ['file' => [], 'interface' => ['CF_Token', 'CF_Email']])
            ->assertJsonPath('data.acme.tlsa.keys', ['rsa' => '3 1 1 '.str_repeat('cd', 32), 'ecdsa' => null]);
    }

    public function test_an_answer_of_another_form_never_fails_the_read_and_never_breaks_the_contract(): void
    {
        $this->acmeRunning();
        $garbage = [
            'certificates' => [
                'not a folder',
                ['name' => ['x'], 'domains' => 'a b', 'server' => 'yes', 'certificates' => [['type' => 'DSA', 'not_after' => 'tomorrow'], 5]],
                ['name' => 'ok.example.org', 'domains' => ['ok.example.org', 7, ['x']], 'server' => true, 'certificates' => [['type' => 'ECDSA', 'not_after' => 99999999999999, 'issuer' => ['x'], 'renew_at' => -5, 'acme_server' => 12]]],
            ],
            'mailcow_hostname' => ['x'],
            'skip_lets_encrypt' => null,
            'acme_server' => 5,
            'key_type' => 'dsa',
            'tlsa' => 'none',
            'ca_certificates' => ['x', ['subject' => 5, 'not_after' => 'never', 'source' => 'vault']],
            'dns_credentials' => ['file' => 'CF_Token', 'ui' => [5, 'CF_Email', ['x']]],
        ];

        foreach ([$garbage, 'a string', ['certificates' => 'none'], []] as $serviceStatus) {
            $this->dockerApi()->withProcessManager('acme-mailcow', 'status', fn (): array => $this->pmStatus([
                'started' => 'yesterday', 'ready' => 'yes', 'settings_loaded' => [1], 'settings_error' => ['x'], 'jobs' => ['acme' => 'running', 'Bad Name' => [], 'ok' => ['state' => 'sleeping', 'runs' => -1]],
                'service_status' => $serviceStatus,
            ]));

            // The response is checked against the contract by the test case.
            $response = $this->getJson(self::URI)->assertOk()->assertJsonPath('data.reachable', true)->assertJsonPath('data.startedAt', null)->assertJsonPath('data.ready', null);
            $this->assertSame([], $response->json('data.jobs'));
        }

        $this->dockerApi()->withProcessManager('acme-mailcow', 'status', fn (): array => $this->pmStatus(['service_status' => $garbage]));
        $this->getJson(self::URI)->assertOk()
            ->assertJsonPath('data.acme', null)
            ->assertJsonPath('data.statusError', 'The service reported its status in a form this API does not know.');
    }

    public function test_another_service_has_no_acme_status(): void
    {
        $this->publish('demo', ['service' => 'demo', 'settings' => ['PLAIN' => ['type' => 'text']], 'secrets' => []]);
        $this->dockerApi()->withProcessManager('demo-mailcow', 'status', ['ok' => true, 'service' => 'demo', 'started' => 1797590000, 'ready' => true, 'settings' => [], 'jobs' => [], 'service_status' => self::acmeServiceStatus()]);

        $this->getJson('/api/v2/settings/services/demo/status')->assertOk()
            ->assertJsonPath('data.containerName', 'demo-mailcow')
            ->assertJsonPath('data.reachable', true)
            ->assertJsonPath('data.acme', null)
            ->assertJsonPath('data.statusError', null);
    }
}
