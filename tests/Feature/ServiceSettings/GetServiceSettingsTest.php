<?php

namespace Tests\Feature\ServiceSettings;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Support\ServiceSettings\ServiceSettingsFixtures;
use Tests\TestCase;

/**
 * Feature 015: `GET /settings/services` and `GET /settings/services/{service}`. The settings come
 * from the description the service published (Redis `PM_SERVICES`), their values from the table
 * `service_settings` and from what the running service reports, as upstream's
 * SettingsService::get() combines them. Secrets and access data are never returned.
 */
class GetServiceSettingsTest extends TestCase
{
    use ServiceSettingsFixtures;

    private const URI = '/api/v2/settings/services/acme';

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireServiceSettings();
        $this->asAdmin();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function settings(): array
    {
        return array_column($this->getJson(self::URI)->assertOk()->json('data.settings'), null, 'name');
    }

    public function test_the_services_that_published_settings_are_listed(): void
    {
        $this->publish();
        $this->publish('zeta', ['service' => 'zeta', 'settings' => ['A' => ['type' => 'bool'], 'B' => ['type' => 'number']], 'secrets' => []]);
        $this->publish('broken', '{not json');
        $this->publish('other', self::acmeDescription());
        $this->publish('global', ['service' => 'global', 'settings' => [], 'secrets' => []]);

        $this->getJson('/api/v2/settings/services')->assertOk()->assertExactJson([
            'data' => [
                ['name' => 'acme', 'containerName' => 'acme-mailcow', 'settingCount' => 16, 'publishedAt' => '2026-12-18T12:20:00Z'],
                ['name' => 'zeta', 'containerName' => 'zeta-mailcow', 'settingCount' => 1, 'publishedAt' => null],
            ],
            'meta' => ['total' => 2, 'limit' => 25, 'offset' => 0],
        ]);
        $this->getJson('/api/v2/settings/services?q=ZET')->assertOk()->assertJsonPath('data.*.name', ['zeta']);
        $this->getJson('/api/v2/settings/services?order=desc&limit=1')->assertOk()->assertJsonPath('data.*.name', ['zeta'])->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v2/settings/services?offset=5')->assertOk()->assertJsonPath('data', []);
        $this->assertSame([], $this->dockerApi()->processManagerCalls(), 'the list asks no container');
    }

    public function test_the_list_refuses_invalid_parameters(): void
    {
        $this->withoutRequestValidation();

        $this->getJson('/api/v2/settings/services?sort=published&limit=0')->assertStatus(422)->assertJsonPath('errors.sort.0.code', 'notInList')->assertJsonPath('errors.limit.0.code', 'outOfRange');
    }

    public function test_nothing_published_is_an_empty_list(): void
    {
        $this->getJson('/api/v2/settings/services')->assertOk()->assertExactJson(['data' => [], 'meta' => ['total' => 0, 'limit' => 25, 'offset' => 0]]);
    }

    public function test_every_setting_is_described_by_its_type_in_published_order(): void
    {
        $this->acmeRunning();

        $response = $this->getJson(self::URI)->assertOk()
            ->assertJsonPath('data.service', 'acme')
            ->assertJsonPath('data.containerName', 'acme-mailcow')
            ->assertJsonPath('data.reachable', true);
        $settings = $response->json('data.settings');

        $this->assertSame([
            'ADDITIONAL_SAN' => 'hosts', 'AUTODISCOVER_SAN' => 'bool', 'ONLY_MAILCOW_HOSTNAME' => 'bool', 'ENABLE_SSL_SNI' => 'bool', 'ACME_KEY_TYPE' => 'choice',
            'SKIP_IP_CHECK' => 'bool', 'SKIP_HTTP_VERIFICATION' => 'bool', 'LE_STAGING' => 'bool', 'DIRECTORY_URL' => 'url', 'ACME_DNS_CHALLENGE' => 'bool',
            'ACME_DNS_PROVIDER' => 'choice', 'ACME_ACCOUNT_EMAIL' => 'email', 'ACME_EAB_KID' => 'text', 'ACME_EAB_HMAC_KEY' => 'secret', 'ACME_CA_CERT' => 'pem',
            'ACME_DNS_CREDENTIALS' => 'credentials',
        ], array_column($settings, 'type', 'name'));

        $byName = array_column($settings, null, 'name');
        $this->assertSame(['name' => 'ADDITIONAL_SAN', 'type' => 'hosts', 'value' => [], 'source' => 'mailcowConf', 'applied' => true], $byName['ADDITIONAL_SAN']);
        $this->assertSame(['name' => 'AUTODISCOVER_SAN', 'type' => 'bool', 'value' => true, 'source' => 'mailcowConf', 'applied' => true], $byName['AUTODISCOVER_SAN']);
        $this->assertSame(['name' => 'DIRECTORY_URL', 'type' => 'url', 'value' => '', 'source' => 'mailcowConf', 'applied' => true], $byName['DIRECTORY_URL']);
        $this->assertSame(['name' => 'ACME_ACCOUNT_EMAIL', 'type' => 'email', 'value' => 'admin@example.org', 'source' => 'mailcowConf', 'applied' => true], $byName['ACME_ACCOUNT_EMAIL']);
        $this->assertSame(['name' => 'ACME_KEY_TYPE', 'type' => 'choice', 'value' => 'rsa', 'source' => 'mailcowConf', 'applied' => true, 'choices' => [['value' => 'ecdsa', 'label' => null], ['value' => 'rsa', 'label' => null]]], $byName['ACME_KEY_TYPE']);
        // Not in mailcow.conf and not stored: no value and no source.
        $this->assertSame(['name' => 'ACME_CA_CERT', 'type' => 'pem', 'value' => null, 'source' => null, 'applied' => true], $byName['ACME_CA_CERT']);
        $this->assertSame(['name' => 'ACME_EAB_HMAC_KEY', 'type' => 'secret', 'source' => 'mailcowConf', 'applied' => true, 'isSet' => false], $byName['ACME_EAB_HMAC_KEY']);
        $this->assertSame('dns_xxx', $byName['ACME_DNS_PROVIDER']['value'], 'a value of mailcow.conf need not be a choice');
    }

    /**
     * The answer of `mailcow-pm status` as a mailcow 2026-12a installation gave it (anonymised),
     * sent back unchanged: 14 of the 16 settings are reported, every value is a string, the
     * secret says only whether it is set, and nothing is stored.
     */
    public function test_the_recorded_answer_of_a_real_installation_is_read(): void
    {
        $this->publish();
        $recorded = self::recordedStatus();
        $this->dockerApi()->withProcessManager('acme-mailcow', 'status', $recorded);

        $response = $this->getJson(self::URI)->assertOk()->assertJsonPath('data.reachable', true);
        $settings = array_column($response->json('data.settings'), null, 'name');

        $this->assertCount(16, $settings);
        $this->assertSame(14, count($recorded['settings']));
        $this->assertSame([
            'ADDITIONAL_SAN' => [], 'AUTODISCOVER_SAN' => true, 'ONLY_MAILCOW_HOSTNAME' => false, 'ENABLE_SSL_SNI' => false, 'ACME_KEY_TYPE' => 'rsa',
            'SKIP_IP_CHECK' => false, 'SKIP_HTTP_VERIFICATION' => false, 'LE_STAGING' => false, 'DIRECTORY_URL' => '', 'ACME_DNS_CHALLENGE' => false,
            'ACME_DNS_PROVIDER' => 'dns_xxx', 'ACME_ACCOUNT_EMAIL' => 'admin@example.org', 'ACME_EAB_KID' => '', 'ACME_CA_CERT' => null,
        ], array_column(array_filter($settings, fn (array $s): bool => array_key_exists('value', $s)), 'value', 'name'));
        $this->assertSame(['mailcowConf'], array_values(array_unique(array_column(array_intersect_key($settings, $recorded['settings']), 'source'))));
        $this->assertSame([null, null], [$settings['ACME_CA_CERT']['source'], $settings['ACME_DNS_CREDENTIALS']['source']], 'not in mailcow.conf and never set');
        $this->assertSame([true], array_values(array_unique(array_column($settings, 'applied'))));
        $this->assertSame([false, false, []], [$settings['ACME_EAB_HMAC_KEY']['isSet'], $settings['ACME_DNS_CREDENTIALS']['isSet'], $settings['ACME_DNS_CREDENTIALS']['names']]);
    }

    public function test_choices_come_in_the_order_the_classic_page_presents_them_with_their_names(): void
    {
        $this->acmeRunning();
        $apis = self::fixture('dns-apis.json')['dns_apis'];
        $expected = array_keys($apis);
        usort($expected, fn (string $a, string $b): int => [$a !== 'dns_servercow', strtolower($apis[$a]['name']), $a] <=> [$b !== 'dns_servercow', strtolower($apis[$b]['name']), $b]);

        $choices = $this->settings()['ACME_DNS_PROVIDER']['choices'];

        $this->assertCount(194, $choices);
        $this->assertSame($expected, array_column($choices, 'value'), "upstream's DnsProviders::all() order");
        $this->assertSame(['value' => 'dns_servercow', 'label' => $apis['dns_servercow']['name']], $choices[0]);
        $this->assertSame($apis['dns_cf']['name'], array_column($choices, 'label', 'value')['dns_cf']);
    }

    public function test_access_data_lists_the_fields_of_every_selectable_entry_and_no_value(): void
    {
        $this->store(['ACME_DNS_PROVIDER' => 'dns_cf', 'ACME_DNS_CREDENTIALS' => 'CF_Token='.self::MARKER_CREDENTIAL."\nCF_Email=dns-contact@example.net"]);
        $this->acmeRunning();

        $response = $this->getJson(self::URI)->assertOk();
        $credentials = array_column($response->json('data.settings'), null, 'name')['ACME_DNS_CREDENTIALS'];

        $this->assertSame(['name', 'type', 'source', 'applied', 'isSet', 'names', 'selectedBy', 'fieldSets'], array_keys($credentials));
        $this->assertSame(['interface', true, true, ['CF_Token', 'CF_Email'], 'ACME_DNS_PROVIDER'], [$credentials['source'], $credentials['applied'], $credentials['isSet'], $credentials['names'], $credentials['selectedBy']]);
        $sets = array_column($credentials['fieldSets'], 'fields', 'selection');
        $this->assertCount(194, $sets);
        $this->assertSame([
            ['name' => 'CF_Key', 'type' => 'secret'], ['name' => 'CF_Email', 'type' => 'text'], ['name' => 'CF_Token', 'type' => 'secret'],
            ['name' => 'CF_Account_ID', 'type' => 'text'], ['name' => 'CF_Zone_ID', 'type' => 'text'],
        ], $sets['dns_cf']);
        $this->assertStringNotContainsString(self::MARKER_CREDENTIAL, (string) $response->getContent());
        $this->assertStringNotContainsString('dns-contact@example.net', (string) $response->getContent(), 'also the text fields of access data are write-only');
    }

    public function test_a_stored_value_overrides_mailcow_conf_and_says_whether_the_service_uses_it(): void
    {
        $this->store(['ADDITIONAL_SAN' => 'smtp.example.org,imap.*', 'ACME_KEY_TYPE' => 'ecdsa', 'ACME_EAB_HMAC_KEY' => self::MARKER_SECRET]);
        $this->store(['LE_STAGING' => 'y', 'ADDITIONAL_SAN' => 'global.example.org'], 'global');
        $this->acmeRunning();
        // Stored after the service loaded its settings: not applied yet.
        $this->store(['AUTODISCOVER_SAN' => 'n', 'ACME_EAB_KID' => 'kid_1']);

        $response = $this->getJson(self::URI)->assertOk();
        $settings = array_column($response->json('data.settings'), null, 'name');

        $this->assertSame(['value' => ['smtp.example.org', 'imap.*'], 'source' => 'interface', 'applied' => true], array_intersect_key($settings['ADDITIONAL_SAN'], ['value' => 1, 'source' => 1, 'applied' => 1]));
        $this->assertSame(['value' => 'ecdsa', 'source' => 'interface', 'applied' => true], array_intersect_key($settings['ACME_KEY_TYPE'], ['value' => 1, 'source' => 1, 'applied' => 1]));
        $this->assertSame(['value' => true, 'source' => 'global', 'applied' => true], array_intersect_key($settings['LE_STAGING'], ['value' => 1, 'source' => 1, 'applied' => 1]));
        $this->assertSame(['value' => false, 'source' => 'interface', 'applied' => false], array_intersect_key($settings['AUTODISCOVER_SAN'], ['value' => 1, 'source' => 1, 'applied' => 1]));
        $this->assertSame(['value' => 'kid_1', 'source' => 'interface', 'applied' => false], array_intersect_key($settings['ACME_EAB_KID'], ['value' => 1, 'source' => 1, 'applied' => 1]));
        $this->assertSame(['name' => 'ACME_EAB_HMAC_KEY', 'type' => 'secret', 'source' => 'interface', 'applied' => true, 'isSet' => true], $settings['ACME_EAB_HMAC_KEY']);
        $this->assertStringNotContainsString(self::MARKER_SECRET, (string) $response->getContent());
    }

    public function test_a_reset_value_the_service_still_uses_is_not_applied(): void
    {
        $this->store(['AUTODISCOVER_SAN' => 'n']);
        $this->acmeRunning();
        DB::table('service_settings')->where('service', 'acme')->delete();

        $setting = $this->settings()['AUTODISCOVER_SAN'];

        // As upstream: the value the service reports, attributed to mailcow.conf, and not applied.
        $this->assertSame(['value' => false, 'source' => 'mailcowConf', 'applied' => false], array_intersect_key($setting, ['value' => 1, 'source' => 1, 'applied' => 1]));
    }

    public function test_a_service_that_does_not_answer_still_shows_what_is_stored(): void
    {
        $this->publish();
        $this->store(['ADDITIONAL_SAN' => 'smtp.example.org', 'ACME_EAB_HMAC_KEY' => self::MARKER_SECRET]);

        foreach (['stopped', 'unreachable', 'timeout', 'danger:pm crashed'] as $mode) {
            $mode === 'stopped' ? $this->acmeStopped() : $this->dockerApi()->failNext('pm.status', $mode);

            $response = $this->getJson(self::URI)->assertOk()->assertJsonPath('data.reachable', false);
            $settings = array_column($response->json('data.settings'), null, 'name');

            $this->assertSame([null], array_values(array_unique(array_column($settings, 'applied'))), $mode);
            $this->assertSame(['value' => ['smtp.example.org'], 'source' => 'interface'], array_intersect_key($settings['ADDITIONAL_SAN'], ['value' => 1, 'source' => 1]));
            $this->assertSame(['value' => null, 'source' => null], array_intersect_key($settings['AUTODISCOVER_SAN'], ['value' => 1, 'source' => 1]));
            $this->assertTrue($settings['ACME_EAB_HMAC_KEY']['isSet']);
            $this->assertFalse($settings['ACME_DNS_CREDENTIALS']['isSet']);
            $this->assertCount(194, $settings['ACME_DNS_PROVIDER']['choices'], 'the description stays readable');
        }
    }

    public function test_the_status_read_waits_thirty_seconds_at_most(): void
    {
        $this->acmeRunning();

        $this->getJson(self::URI)->assertOk();

        $this->assertSame([['service' => 'acme-mailcow', 'task' => 'status', 'timeout' => 30.0]], $this->dockerApi()->processManagerCalls());
    }

    public function test_types_this_api_does_not_know_are_left_out_and_listed_secrets_stay_hidden(): void
    {
        $this->publish('demo', [
            'service' => 'demo',
            'settings' => ['PLAIN' => ['type' => 'text'], 'FUTURE' => ['type' => 'number'], 'HIDDEN' => ['type' => 'text'], 'MODE' => ['type' => 'choice', 'values_from' => 'modes'], 'LOGIN' => ['type' => 'credentials']],
            'secrets' => ['HIDDEN', 'UNKNOWN'],
            'info' => ['modes' => ['fast', 'slow']],
        ]);
        $this->store(['PLAIN' => 'shown', 'HIDDEN' => 'MooHiddenText', 'FUTURE' => '5'], 'demo');
        $this->dockerApi()->withProcessManager('demo-mailcow', 'status', ['ok' => true, 'settings' => ['PLAIN' => ['value' => 'shown', 'source' => 'service'], 'HIDDEN' => ['value' => null, 'set' => true, 'source' => 'service']]]);

        $response = $this->getJson('/api/v2/settings/services/demo')->assertOk();
        $settings = array_column($response->json('data.settings'), null, 'name');

        $this->assertSame(['PLAIN', 'HIDDEN', 'MODE', 'LOGIN'], array_keys($settings));
        $this->assertSame('shown', $settings['PLAIN']['value']);
        $this->assertNull($settings['HIDDEN']['value'], 'a setting the service lists as secret is never shown, whatever its type');
        $this->assertStringNotContainsString('MooHiddenText', (string) $response->getContent());
        $this->assertSame([['value' => 'fast', 'label' => null], ['value' => 'slow', 'label' => null]], $settings['MODE']['choices']);
        $this->assertSame([null, null], [$settings['LOGIN']['selectedBy'], $settings['LOGIN']['fieldSets']], 'nothing limits the names');
    }

    public function test_the_version_tag_covers_the_stored_values_only(): void
    {
        $this->acmeRunning();

        $first = $this->getJson(self::URI)->assertOk();
        $tag = $first->json('data.etag');
        $first->assertHeader('ETag', $tag);
        $this->assertMatchesRegularExpression('/^"[A-Za-z0-9_-]{43}"$/', $tag);

        $this->acmeStopped();
        $this->assertSame($tag, $this->getJson(self::URI)->json('data.etag'), 'what the service reports does not change the tag');
        $this->store(['LE_STAGING' => 'y'], 'global');
        $this->assertSame($tag, $this->getJson(self::URI)->json('data.etag'), 'another scope does not change the tag');

        $this->store(['ACME_EAB_HMAC_KEY' => self::MARKER_SECRET]);
        $changed = $this->getJson(self::URI)->json('data.etag');
        $this->assertNotSame($tag, $changed);
        $this->assertStringNotContainsString(base64_encode(hash('sha256', self::MARKER_SECRET, true)), $changed);
        $this->store(['ACME_EAB_HMAC_KEY' => self::MARKER_SECRET.'2']);
        $this->assertNotSame($changed, $this->getJson(self::URI)->json('data.etag'), 'a changed secret changes the tag');
    }

    public function test_a_service_that_published_nothing_usable_is_not_found_also_under_an_invalid_name(): void
    {
        $this->publish('broken', '{not json');
        $this->publish('other', self::acmeDescription());
        $this->publish('lower', ['service' => 'lower', 'settings' => ['lower_case' => ['type' => 'bool']], 'secrets' => []]);
        $this->publish('typeless', ['service' => 'typeless', 'settings' => ['A' => 'bool'], 'secrets' => []]);
        $this->publish('global', ['service' => 'global', 'settings' => [], 'secrets' => []]);

        foreach (['unknown', 'broken', 'other', 'lower', 'typeless', 'global', 'acme-mailcow'] as $service) {
            foreach (['', '/status'] as $suffix) {
                $this->getJson("/api/v2/settings/services/{$service}{$suffix}")->assertNotFound()->assertJsonPath('type', 'about:blank');
            }
        }

        $this->withoutRequestValidation();

        foreach (['ACME', 'a.b', 'acme%2Fx', '-acme', str_repeat('a', 33)] as $service) {
            $this->getJson("/api/v2/settings/services/{$service}")->assertNotFound();
        }

        $this->assertSame([], $this->dockerApi()->processManagerCalls());
    }

    public function test_an_unavailable_shared_store_is_a_temporary_failure(): void
    {
        $this->publish();
        config(['database.redis.mailcow.port' => 1]);
        $this->app->forgetInstance('redis');
        Redis::clearResolvedInstances();

        foreach (['/api/v2/settings/services', self::URI, self::URI.'/status'] as $uri) {
            $this->getJson($uri)->assertStatus(503)->assertJsonPath('type', '/api/v2/problems/temporary-failure')->assertJsonPath('dependency', 'sharedStore')->assertHeader('Retry-After');
        }

        $this->assertSame([], $this->dockerApi()->processManagerCalls());
    }
}
