<?php

namespace Tests\Feature\ServiceSettings;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ServiceSettings\ServiceSettingsFixtures;
use Tests\TestCase;

/**
 * Feature 015: `PATCH /settings/services/{service}`. Values are checked by the type of their
 * setting as upstream's Types.php checks them and stored in the form mailcow.conf uses; `null`
 * removes a stored value. Several values are stored together or not at all, and every bad entry is
 * named (legacy stops at the first). The service is then asked to read its settings again, and a
 * service that does not answer does not fail the change (legacy warns). The audit record names the
 * settings, never a value.
 */
class UpdateServiceSettingsTest extends TestCase
{
    use ServiceSettingsFixtures;

    private const URI = '/api/v2/settings/services/acme';

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireServiceSettings();
        $this->asAdmin();
    }

    private static function certificate(string $name = 'a'): string
    {
        return trim((string) file_get_contents(__DIR__."/../../fixtures/legacy/service-setting-types/cert-{$name}.pem"));
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function patch_(array $values, array $headers = []): TestResponse
    {
        return $this->send('PATCH', self::URI, ['values' => $values], $headers);
    }

    public function test_values_of_every_type_are_stored_as_mailcow_conf_writes_them(): void
    {
        $this->acmeRunning();
        $before = $this->getJson(self::URI)->json('data.etag');

        $response = $this->patch_([
            'ADDITIONAL_SAN' => ['SMTP.example.org', 'imap.*'],
            'AUTODISCOVER_SAN' => false,
            'ENABLE_SSL_SNI' => true,
            'ACME_KEY_TYPE' => 'RSA',
            'DIRECTORY_URL' => ' https://acme.example.org/directory ',
            'ACME_ACCOUNT_EMAIL' => 'ca@example.org',
            'ACME_EAB_KID' => 'kid_1',
            'ACME_EAB_HMAC_KEY' => self::MARKER_SECRET,
            'ACME_CA_CERT' => str_replace("\n", "\r\n", self::certificate())."\r\n\r\n".self::certificate('b')."\n",
            'ACME_DNS_PROVIDER' => 'DNS_CF',
            'ACME_DNS_CREDENTIALS' => [['name' => 'CF_Token', 'value' => self::MARKER_CREDENTIAL], ['name' => 'CF_Email', 'value' => 'admin@example.org']],
        ])->assertOk();

        $this->assertSame([
            'ACME_ACCOUNT_EMAIL' => 'ca@example.org',
            'ACME_CA_CERT' => self::certificate()."\n".self::certificate('b'),
            'ACME_DNS_CREDENTIALS' => 'CF_Token='.self::MARKER_CREDENTIAL."\nCF_Email=admin@example.org",
            'ACME_DNS_PROVIDER' => 'dns_cf',
            'ACME_EAB_HMAC_KEY' => self::MARKER_SECRET,
            'ACME_EAB_KID' => 'kid_1',
            'ACME_KEY_TYPE' => 'rsa',
            'ADDITIONAL_SAN' => 'smtp.example.org,imap.*',
            'AUTODISCOVER_SAN' => 'n',
            'DIRECTORY_URL' => 'https://acme.example.org/directory',
            'ENABLE_SSL_SNI' => 'y',
        ], $this->stored());

        $response->assertJsonPath('meta', ['reloaded' => true])->assertJsonPath('data.reachable', true)->assertHeader('ETag', $response->json('data.etag'));
        $this->assertNotSame($before, $response->json('data.etag'));
        $settings = array_column($response->json('data.settings'), null, 'name');
        $this->assertSame(['value' => ['smtp.example.org', 'imap.*'], 'source' => 'interface', 'applied' => true], array_intersect_key($settings['ADDITIONAL_SAN'], ['value' => 1, 'source' => 1, 'applied' => 1]));
        $this->assertSame(['value' => 'rsa', 'source' => 'interface', 'applied' => true], array_intersect_key($settings['ACME_KEY_TYPE'], ['value' => 1, 'source' => 1, 'applied' => 1]));
        $this->assertSame([true, true, ['CF_Token', 'CF_Email']], [$settings['ACME_DNS_CREDENTIALS']['isSet'], $settings['ACME_DNS_CREDENTIALS']['applied'], $settings['ACME_DNS_CREDENTIALS']['names']]);
        $this->assertSame(self::certificate()."\n".self::certificate('b'), $settings['ACME_CA_CERT']['value']);

        // The read of the version tag above, then the reload and the read of the result.
        $this->assertSame(['status', 'reload', 'status'], array_column($this->dockerApi()->processManagerCalls(), 'task'));
        $this->assertSame([30.0, 30.0, 30.0], array_column($this->dockerApi()->processManagerCalls(), 'timeout'));

        $records = $this->auditOf('serviceSettingsUpdate');
        $this->assertCount(1, $records);
        $this->assertSame(['success', 'service', 'acme', 'acme'], [$records[0]->outcome, $records[0]->target_type, $records[0]->target_id, $records[0]->target_name]);
        $this->assertSame([
            'changed' => ['ADDITIONAL_SAN', 'AUTODISCOVER_SAN', 'ENABLE_SSL_SNI', 'ACME_KEY_TYPE', 'DIRECTORY_URL', 'ACME_ACCOUNT_EMAIL', 'ACME_EAB_KID', 'ACME_EAB_HMAC_KEY', 'ACME_CA_CERT', 'ACME_DNS_PROVIDER', 'ACME_DNS_CREDENTIALS'],
            'reset' => [],
        ], $records[0]->details);
    }

    public function test_null_removes_a_stored_value_and_values_can_be_changed_in_the_same_request(): void
    {
        $this->store(['ADDITIONAL_SAN' => 'smtp.example.org', 'AUTODISCOVER_SAN' => 'n', 'ACME_EAB_HMAC_KEY' => self::MARKER_SECRET]);
        $this->acmeRunning();

        $response = $this->patch_(['ADDITIONAL_SAN' => null, 'LE_STAGING' => null, 'ACME_EAB_HMAC_KEY' => null, 'ACME_EAB_KID' => 'kid_2', 'AUTODISCOVER_SAN' => false])->assertOk();

        $this->assertSame(['ACME_EAB_KID' => 'kid_2', 'AUTODISCOVER_SAN' => 'n'], $this->stored());
        $settings = array_column($response->json('data.settings'), null, 'name');
        $this->assertSame(['value' => [], 'source' => 'mailcowConf', 'applied' => true], array_intersect_key($settings['ADDITIONAL_SAN'], ['value' => 1, 'source' => 1, 'applied' => 1]));
        $this->assertFalse($settings['ACME_EAB_HMAC_KEY']['isSet']);
        // Only what changed is named: LE_STAGING was not stored, AUTODISCOVER_SAN kept its value.
        $this->assertSame(['changed' => ['ACME_EAB_KID'], 'reset' => ['ADDITIONAL_SAN', 'ACME_EAB_HMAC_KEY']], $this->successesOf('serviceSettingsUpdate')[0]->details);
    }

    public function test_empty_values_are_stored_as_empty_and_settings_that_are_not_sent_keep_their_value(): void
    {
        $this->store(['ACME_EAB_HMAC_KEY' => self::MARKER_SECRET, 'ACME_DNS_CREDENTIALS' => 'CF_Token=x', 'DIRECTORY_URL' => 'https://acme.example.org/dir']);
        $this->acmeRunning();

        $response = $this->patch_(['DIRECTORY_URL' => '', 'ACME_EAB_KID' => '', 'ACME_CA_CERT' => '', 'ADDITIONAL_SAN' => [], 'ACME_DNS_CREDENTIALS' => []])->assertOk();

        $this->assertSame(['ACME_CA_CERT' => '', 'ACME_DNS_CREDENTIALS' => '', 'ACME_EAB_HMAC_KEY' => self::MARKER_SECRET, 'ACME_EAB_KID' => '', 'ADDITIONAL_SAN' => '', 'DIRECTORY_URL' => ''], $this->stored());
        $settings = array_column($response->json('data.settings'), null, 'name');
        $this->assertSame([false, []], [$settings['ACME_DNS_CREDENTIALS']['isSet'], $settings['ACME_DNS_CREDENTIALS']['names']]);
        $this->assertTrue($settings['ACME_EAB_HMAC_KEY']['isSet'], 'a secret that is not sent is kept');
        $this->assertSame('interface', $settings['DIRECTORY_URL']['source']);
    }

    public function test_a_request_that_changes_nothing_writes_no_record_and_still_asks_for_a_reload(): void
    {
        $this->store(['AUTODISCOVER_SAN' => 'n']);
        $this->acmeRunning();
        $tag = $this->getJson(self::URI)->json('data.etag');

        $this->patch_(['AUTODISCOVER_SAN' => false, 'LE_STAGING' => null])->assertOk()->assertJsonPath('data.etag', $tag)->assertJsonPath('meta.reloaded', true);

        $this->assertSame([], $this->auditOf('serviceSettingsUpdate'));
        $this->assertContains('reload', array_column($this->dockerApi()->processManagerCalls(), 'task'));
    }

    public function test_one_invalid_entry_refuses_the_whole_request_and_every_bad_entry_is_named(): void
    {
        $this->store(['ACME_DNS_PROVIDER' => 'dns_cf']);
        $this->acmeRunning();
        $this->withoutRequestValidation();

        $response = $this->patch_([
            'LE_STAGING' => true,
            'UNKNOWN_NAME' => 'x',
            'AUTODISCOVER_SAN' => 'yes',
            'ADDITIONAL_SAN' => ['ok.example.org', 'bad host', '*.com', 'a.example.org,b.example.org', 5],
            'DIRECTORY_URL' => 'http://acme.example.org/directory',
            'ACME_ACCOUNT_EMAIL' => 'not-an-address',
            'ACME_EAB_KID' => 'has space',
            'ACME_EAB_HMAC_KEY' => 'short',
            'ACME_CA_CERT' => "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----",
            'ACME_KEY_TYPE' => 'ed25519',
            'ACME_DNS_CREDENTIALS' => [
                ['name' => '1bad', 'value' => 'x'], ['name' => 'CF_Token', 'value' => 'has space'], ['name' => 'CF_Token', 'value' => 'x'],
                ['name' => 'HE_Username', 'value' => 'x'], ['name' => 'CF_Email', 'value' => '-leading'], 'CF_Key=x', ['name' => 'CF_Key'], ['name' => 'CF_Key', 'value' => 'x', 'comment' => 'y'],
                ['name' => 'CF_Zone_ID', 'value' => "x\nLD_PRELOAD=/tmp/x"],
            ],
        ])->assertStatus(422)->assertJsonPath('type', '/api/v2/problems/validation-failed');

        $codes = array_map(fn (array $violations): array => array_map(fn (array $v): array => [$v['code']] + array_intersect_key($v['params'], ['format' => 1, 'expected' => 1, 'allowed' => 1, 'duplicateOf' => 1]), $violations), $response->json('errors'));
        $fields = ['CF_Key', 'CF_Email', 'CF_Token', 'CF_Account_ID', 'CF_Zone_ID'];
        $this->assertEquals([
            'values.UNKNOWN_NAME' => [['unknownField']],
            'values.AUTODISCOVER_SAN' => [['invalidType', 'expected' => 'boolean']],
            'values.ADDITIONAL_SAN.1' => [['invalidFormat', 'format' => 'serviceHostName']],
            'values.ADDITIONAL_SAN.2' => [['invalidFormat', 'format' => 'serviceHostName']],
            'values.ADDITIONAL_SAN.3' => [['invalidFormat', 'format' => 'serviceHostName']],
            'values.ADDITIONAL_SAN.4' => [['invalidType', 'expected' => 'string']],
            'values.DIRECTORY_URL' => [['invalidFormat', 'format' => 'httpsUrl']],
            'values.ACME_ACCOUNT_EMAIL' => [['invalidFormat', 'format' => 'email']],
            'values.ACME_EAB_KID' => [['invalidFormat', 'format' => 'serviceText']],
            'values.ACME_EAB_HMAC_KEY' => [['invalidFormat', 'format' => 'serviceSecret']],
            'values.ACME_CA_CERT' => [['invalidFormat', 'format' => 'pemCertificates']],
            'values.ACME_KEY_TYPE' => [['notInList', 'allowed' => ['ecdsa', 'rsa']]],
            'values.ACME_DNS_CREDENTIALS.0.name' => [['invalidFormat', 'format' => 'credentialName']],
            'values.ACME_DNS_CREDENTIALS.1.value' => [['invalidFormat', 'format' => 'credentialValue']],
            'values.ACME_DNS_CREDENTIALS.2.name' => [['duplicate', 'duplicateOf' => 'values.ACME_DNS_CREDENTIALS.1.name']],
            'values.ACME_DNS_CREDENTIALS.3.name' => [['notInList', 'allowed' => $fields]],
            'values.ACME_DNS_CREDENTIALS.4.value' => [['invalidFormat', 'format' => 'credentialText']],
            'values.ACME_DNS_CREDENTIALS.5' => [['invalidType', 'expected' => 'object']],
            'values.ACME_DNS_CREDENTIALS.6.value' => [['required']],
            // The member is not named: a credential's members are `name` and `value`, anything else may be a secret.
            'values.ACME_DNS_CREDENTIALS.7' => [['unknownField']],
            'values.ACME_DNS_CREDENTIALS.8.value' => [['invalidFormat', 'format' => 'credentialValue']],
        ], $codes);

        $this->assertSame(['ACME_DNS_PROVIDER' => 'dns_cf'], $this->stored(), 'nothing was stored, also not the valid entry');
        $this->assertSame([], $this->dockerApi()->processManagerCalls());
        $this->assertSame(['validationFailed'], array_column($this->refusalsOf('serviceSettingsUpdate'), 'failure_reason'));
        $this->assertSame([], $this->successesOf('serviceSettingsUpdate'));
    }

    public function test_invalid_json_types_lengths_and_control_characters_are_refused(): void
    {
        $this->acmeRunning();
        $this->withoutRequestValidation();

        $response = $this->patch_([
            'ADDITIONAL_SAN' => 'smtp.example.org',
            'DIRECTORY_URL' => 5,
            'ACME_EAB_KID' => "kid\nACME_DNS_CHALLENGE=y",
            'ACME_EAB_HMAC_KEY' => ['x'],
            'ACME_ACCOUNT_EMAIL' => '',
            'ACME_KEY_TYPE' => '',
            'ACME_DNS_PROVIDER' => str_repeat('a', 2049),
            'ACME_CA_CERT' => str_repeat('A', 65536),
            'ACME_DNS_CREDENTIALS' => 'CF_Token=x',
            'ENABLE_SSL_SNI' => 1,
        ])->assertStatus(422);

        $codes = array_map(fn (array $violations): array => array_map(fn (array $v): array => [$v['code']] + array_intersect_key($v['params'], ['format' => 1, 'expected' => 1, 'max' => 1]), $violations), $response->json('errors'));
        $this->assertEquals([
            'values.ADDITIONAL_SAN' => [['invalidType', 'expected' => 'array']],
            'values.DIRECTORY_URL' => [['invalidType', 'expected' => 'string']],
            'values.ACME_EAB_KID' => [['invalidFormat', 'format' => 'singleLine']],
            'values.ACME_EAB_HMAC_KEY' => [['invalidType', 'expected' => 'string']],
            'values.ACME_ACCOUNT_EMAIL' => [['invalidFormat', 'format' => 'email']],
            'values.ACME_KEY_TYPE' => [['notInList']],
            'values.ACME_DNS_PROVIDER' => [['tooLong', 'max' => 2048]],
            'values.ACME_CA_CERT' => [['tooLong', 'max' => 65535]],
            'values.ACME_DNS_CREDENTIALS' => [['invalidType', 'expected' => 'array']],
            'values.ENABLE_SSL_SNI' => [['invalidType', 'expected' => 'boolean']],
        ], $codes);
        $this->assertSame([], $this->stored());

        $this->patch_(['ACME_DNS_PROVIDER' => 'dns_cf', 'ACME_DNS_CREDENTIALS' => array_map(fn (int $i): array => ['name' => "K{$i}", 'value' => 'v'], range(1, 51))])
            ->assertStatus(422)->assertJson(['errors' => ['values.ACME_DNS_CREDENTIALS' => [['code' => 'tooMany', 'params' => ['max' => 50], 'message' => 'Must contain at most 50 items.']]]])->assertJsonCount(1, 'errors');
        $this->patch_(['ADDITIONAL_SAN' => array_fill(0, 137, str_repeat('a', 11).'.org')])->assertStatus(422)->assertJson(['errors' => ['values.ADDITIONAL_SAN' => [['code' => 'tooLong', 'params' => ['max' => 2048], 'message' => 'Must be at most 2048 characters long.']]]])->assertJsonCount(1, 'errors');
        $this->patch_(['ACME_DNS_CREDENTIALS' => [['name' => 'A', 'value' => str_repeat('x', 1025)]]])->assertStatus(422)->assertJson(['errors' => ['values.ACME_DNS_CREDENTIALS.0.value' => [['code' => 'tooLong', 'params' => ['max' => 1024], 'message' => 'Must be at most 1024 characters long.']]]])->assertJsonCount(1, 'errors');
        $this->assertSame([], $this->stored());
    }

    public function test_the_body_must_be_values_and_invalid_or_malformed_bodies_are_refused(): void
    {
        $this->acmeRunning();
        $this->withoutRequestValidation();

        $this->send('PATCH', self::URI, [])->assertStatus(422)->assertJsonPath('errors.body.0.code', 'required');
        $this->send('PATCH', self::URI, ['values' => []])->assertStatus(422)->assertJsonPath('errors.values.0.code', 'required');
        $this->send('PATCH', self::URI, ['values' => ['a', 'b']])->assertStatus(422)->assertJsonPath('errors.values.0.code', 'invalidType');
        $this->send('PATCH', self::URI, ['values' => 'AUTODISCOVER_SAN=n'])->assertStatus(422)->assertJsonPath('errors.values.0.code', 'invalidType');
        $this->send('PATCH', self::URI, ['values' => ['AUTODISCOVER_SAN' => false], 'task' => 'call', 'command' => 'x'])->assertStatus(422)
            ->assertJsonPath('errors.task.0.code', 'unknownField')->assertJsonPath('errors.command.0.code', 'unknownField');
        // A setting sent beside `values`: refused, and a name of another form than a member's is not repeated.
        $this->send('PATCH', self::URI, ['AUTODISCOVER_SAN' => false])->assertStatus(422)->assertJsonPath('errors.body.0.code', 'unknownField')->assertJsonMissingPath('errors.AUTODISCOVER_SAN');

        $server = $this->transformHeadersToServerVars(['Accept' => 'application/json'] + $this->csrf());
        $this->call('PATCH', self::URI, [], [], [], $server + ['CONTENT_TYPE' => 'application/merge-patch+json'], '{"values": {"AUTODISCOVER_SAN": fal')->assertStatus(400);
        $this->call('PATCH', self::URI, [], [], [], $server + ['CONTENT_TYPE' => 'application/merge-patch+json'], "{\"values\": {\"ACME_EAB_KID\": \"\xff\xfe\"}}")->assertStatus(400);
        $this->call('PATCH', self::URI, [], [], [], $server + ['CONTENT_TYPE' => 'text/plain'], '{"values": {"AUTODISCOVER_SAN": false}}')->assertStatus(415);

        $this->assertSame([], $this->stored());
        $this->assertSame([], $this->dockerApi()->processManagerCalls());
    }

    public function test_access_data_takes_the_fields_of_the_selected_entry_and_other_names_are_invalid(): void
    {
        $this->acmeRunning(['ACME_DNS_PROVIDER' => 'dns_he']);
        $this->withoutRequestValidation();
        $he = [['name' => 'HE_Username', 'value' => 'user'], ['name' => 'HE_Password', 'value' => self::MARKER_CREDENTIAL]];
        $cf = [['name' => 'CF_Token', 'value' => self::MARKER_CREDENTIAL]];

        // Neither sent nor stored: the value the running service reports selects the fields.
        $this->patch_(['ACME_DNS_CREDENTIALS' => $cf])->assertStatus(422)
            ->assertJson(['errors' => ['values.ACME_DNS_CREDENTIALS.0.name' => [['code' => 'notInList', 'params' => ['allowed' => ['HE_Username', 'HE_Password']], 'message' => 'Not a field of the selected entry.']]]])->assertJsonCount(1, 'errors');
        $this->assertSame(['status'], array_column($this->dockerApi()->processManagerCalls(), 'task'));
        $this->patch_(['ACME_DNS_CREDENTIALS' => $he])->assertOk();
        $this->assertSame(['ACME_DNS_CREDENTIALS' => "HE_Username=user\nHE_Password=".self::MARKER_CREDENTIAL], $this->stored());

        // Sent in the same request: it wins over the stored and the reported value.
        $this->assertSame('notInList', $this->patch_(['ACME_DNS_PROVIDER' => 'dns_cf', 'ACME_DNS_CREDENTIALS' => $he])->assertStatus(422)->json('errors')['values.ACME_DNS_CREDENTIALS.0.name'][0]['code']);
        $this->patch_(['ACME_DNS_PROVIDER' => 'dns_cf', 'ACME_DNS_CREDENTIALS' => $cf])->assertOk();

        // Stored: it wins over the reported value. Changing the provider alone leaves the access data as it is, as in legacy.
        $this->patch_(['ACME_DNS_CREDENTIALS' => $he])->assertStatus(422);
        $this->patch_(['ACME_DNS_PROVIDER' => 'dns_he'])->assertOk();
        $this->assertSame(['ACME_DNS_CREDENTIALS' => 'CF_Token='.self::MARKER_CREDENTIAL, 'ACME_DNS_PROVIDER' => 'dns_he'], $this->stored());

        // A field of the type `url` takes an https address, a `text` field names and IDs.
        $errors = $this->patch_(['ACME_DNS_PROVIDER' => 'dns_acmedns', 'ACME_DNS_CREDENTIALS' => [['name' => 'ACMEDNS_BASE_URL', 'value' => 'http://auth.example.org'], ['name' => 'ACMEDNS_USERNAME', 'value' => 'a/b']]])
            ->assertStatus(422)->json('errors');
        $this->assertSame(['format' => 'httpsUrl'], $errors['values.ACME_DNS_CREDENTIALS.0.value'][0]['params']);
        $this->assertSame(['format' => 'credentialText'], $errors['values.ACME_DNS_CREDENTIALS.1.value'][0]['params']);
        $this->patch_(['ACME_DNS_PROVIDER' => 'dns_acmedns', 'ACME_DNS_CREDENTIALS' => [['name' => 'ACMEDNS_BASE_URL', 'value' => 'https://auth.example.org'], ['name' => 'ACMEDNS_USERNAME', 'value' => ''], ['name' => 'ACMEDNS_PASSWORD', 'value' => '$(id);`x`|"y"']]])->assertOk();
        $this->assertSame("ACMEDNS_BASE_URL=https://auth.example.org\nACMEDNS_USERNAME=\nACMEDNS_PASSWORD=\$(id);`x`|\"y\"", $this->stored()['ACME_DNS_CREDENTIALS']);
    }

    public function test_access_data_for_an_entry_that_is_not_listed_or_while_the_selection_is_reset_is_invalid(): void
    {
        $this->acmeRunning();
        $this->withoutRequestValidation();
        $cf = [['name' => 'CF_Token', 'value' => 'x']];

        // mailcow.conf names a DNS API the service does not list: it takes no access data here.
        $this->assertSame(['allowed' => []], $this->patch_(['ACME_DNS_CREDENTIALS' => $cf])->assertStatus(422)->json('errors')['values.ACME_DNS_CREDENTIALS.0.name'][0]['params']);

        $this->store(['ACME_DNS_PROVIDER' => 'dns_cf']);
        $this->patch_(['ACME_DNS_PROVIDER' => null, 'ACME_DNS_CREDENTIALS' => $cf])->assertStatus(422)
            ->assertJson(['errors' => ['values.ACME_DNS_CREDENTIALS' => [['code' => 'conflictsWith', 'params' => ['field' => 'values.ACME_DNS_PROVIDER'], 'message' => 'Access data cannot be set while the setting that selects its fields is reset.']]]])->assertJsonCount(1, 'errors');
        $this->patch_(['ACME_DNS_PROVIDER' => null, 'ACME_DNS_CREDENTIALS' => null])->assertOk();
        $this->assertSame([], $this->stored());
    }

    public function test_while_the_selecting_value_is_not_known_the_names_are_not_limited_as_in_legacy(): void
    {
        $this->publish();
        $this->acmeStopped();

        $this->patch_(['ACME_DNS_CREDENTIALS' => [['name' => 'Anything', 'value' => 'x']]])->assertOk()->assertJsonPath('meta.reloaded', false)->assertJsonPath('data.reachable', false);

        $this->assertSame(['ACME_DNS_CREDENTIALS' => 'Anything=x'], $this->stored());
    }

    public function test_a_service_that_does_not_reload_keeps_the_stored_values(): void
    {
        $this->acmeRunning();

        foreach (['unreachable', 'timeout', 'danger:reload failed'] as $i => $mode) {
            $this->dockerApi()->failNext('pm.reload', $mode);

            $response = $this->patch_(['ACME_EAB_KID' => "kid_{$i}"])->assertOk()->assertJsonPath('meta.reloaded', false)->assertJsonPath('data.reachable', true);

            $this->assertSame("kid_{$i}", $this->stored()['ACME_EAB_KID']);
            $this->assertFalse(array_column($response->json('data.settings'), null, 'name')['ACME_EAB_KID']['applied'], 'stored and not applied yet');
        }

        $this->assertCount(3, $this->successesOf('serviceSettingsUpdate'));
    }

    public function test_an_outdated_version_tag_is_refused(): void
    {
        $this->acmeRunning();
        $tag = $this->getJson(self::URI)->json('data.etag');
        // The classic interface changed a value in between.
        $this->store(['LE_STAGING' => 'y']);

        $this->patch_(['AUTODISCOVER_SAN' => false], ['If-Match' => $tag])->assertStatus(412)->assertJsonPath('type', 'about:blank');
        $this->assertSame(['LE_STAGING' => 'y'], $this->stored());
        $this->assertSame(['versionOutdated'], array_column($this->refusalsOf('serviceSettingsUpdate'), 'failure_reason'));

        $current = $this->getJson(self::URI)->json('data.etag');
        $this->patch_(['AUTODISCOVER_SAN' => false], ['If-Match' => $current])->assertOk();
        $this->patch_(['AUTODISCOVER_SAN' => true], ['If-Match' => '*'])->assertOk();
        $this->assertSame(['AUTODISCOVER_SAN' => 'y', 'LE_STAGING' => 'y'], $this->stored());
    }

    public function test_only_the_rows_of_the_service_are_touched(): void
    {
        $this->publish('demo', ['service' => 'demo', 'settings' => ['AUTODISCOVER_SAN' => ['type' => 'bool']], 'secrets' => []]);
        $this->store(['AUTODISCOVER_SAN' => 'y'], 'demo');
        $this->store(['AUTODISCOVER_SAN' => 'y'], 'global');
        $this->store(['NOT_PUBLISHED' => 'kept', 'AUTODISCOVER_SAN' => 'y']);
        $this->acmeRunning();

        $this->patch_(['AUTODISCOVER_SAN' => null])->assertOk();

        $this->assertSame(['NOT_PUBLISHED' => 'kept'], $this->stored());
        $this->assertSame(['AUTODISCOVER_SAN' => 'y'], $this->stored('demo'));
        $this->assertSame(['AUTODISCOVER_SAN' => 'y'], $this->stored('global'));
        $this->assertSame(3, DB::table('service_settings')->count());
    }

    public function test_an_unknown_service_is_not_found_before_the_body_is_looked_at(): void
    {
        $this->send('PATCH', '/api/v2/settings/services/unknown', ['values' => ['AUTODISCOVER_SAN' => false]])->assertNotFound();
        $this->assertSame(['notFound'], array_column($this->refusalsOf('serviceSettingsUpdate'), 'failure_reason'));
        $this->assertSame('unknown', $this->refusalsOf('serviceSettingsUpdate')[0]->target_id);
    }
}
