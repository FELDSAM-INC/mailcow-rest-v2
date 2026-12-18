<?php

namespace Tests\Feature\DnsDiagnostics;

use App\Auth\Role;
use App\Clients\SharedStore\SharedStore;
use App\Services\DnsDiagnostics\AcmeTlsaRecords;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\DnsDiagnostics\DiagnosticsTestHelpers;
use Tests\Support\Smtp\FakeSmtpProbe;
use Tests\TestCase;

/**
 * Feature 015 (mailcow 2026-12, legacy dns_diagnostics.php 97-120, 436-453 and 493-506): the TLSA
 * record of the key the server presents on port 25 is the active one, with the key's type when it is
 * one of the ACME client's keys (Redis `ACME_TLSA`); every other ACME key is an optional standby
 * record for switching the key type. TLSA is optional while the host publishes no TLSA record, and
 * missing with "DANE fails" once it publishes some without the active one. mailcow 2026-11 never
 * writes the hash: there is no standby record then. Only administrators get any of this.
 */
class DnsDiagnosticsTlsaTest extends TestCase
{
    use DiagnosticsTestHelpers;

    private const NAME = '_25._tcp.'.self::HOST;

    private const RSA = '3 1 1 1111111111111111111111111111111111111111111111111111111111111111';

    private const OTHER = '3 1 1 cdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcd';

    protected function setUp(): void
    {
        parent::setUp();

        $this->mailcow()->domain('example.org');
        $this->mailcow()->domain('other.example');
        $this->server();
        $this->healthyServer();
        $this->healthyDomain('example.org');
        $this->asAdmin();
    }

    /**
     * The hash as mailcow's ACME client writes it: the presented key is its ECDSA key.
     */
    private function acmeKeys(?string $rsa = self::RSA, ?string $ecdsa = null): void
    {
        foreach (['rsa' => $rsa, 'ecdsa' => $ecdsa ?? self::tlsaDigest()] as $type => $record) {
            $this->redis()->hSet('ACME_TLSA', $type, $record);
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function tlsaChecks(string $name = 'example.org'): array
    {
        return array_filter(self::checksById($this->diagnose($name)->assertOk()), fn (array $check): bool => $check['recordType'] === 'TLSA');
    }

    /**
     * @param  array<string, mixed>  $check
     * @return array{string, bool, string}
     */
    private static function outcome(array $check): array
    {
        return [$check['status'], $check['optional'], $check['state']];
    }

    public function test_without_acme_records_there_is_one_tlsa_check_without_a_key_type(): void
    {
        $checks = $this->tlsaChecks();

        $this->assertSame(['tlsa:25'], array_keys($checks));
        $this->assertSame(['role' => 'active', 'keyType' => null, 'daneFails' => false], $checks['tlsa:25']['tlsa']);
        $this->assertSame(['match', false, 'ok'], self::outcome($checks['tlsa:25']));
        $this->assertSame(['server', 'server', self::NAME, self::tlsaDigest(), [self::tlsaDigest()]], [$checks['tlsa:25']['scope'], $checks['tlsa:25']['group'], $checks['tlsa:25']['recordName'], $checks['tlsa:25']['expected'], $checks['tlsa:25']['found']]);
    }

    public function test_tlsa_is_optional_while_the_host_publishes_no_tlsa_record(): void
    {
        $this->dns()->tlsaRecords(self::NAME);

        $active = $this->tlsaChecks()['tlsa:25'];

        $this->assertSame(['missing', true, 'optional'], self::outcome($active));
        $this->assertSame([[], false], [$active['found'], $active['tlsa']['daneFails']]);
        $this->assertNull($active['reason']);
    }

    public function test_dane_fails_once_tlsa_records_are_published_without_the_active_one(): void
    {
        $this->dns()->tlsaRecords(self::NAME, strtoupper(self::OTHER), self::RSA);

        $response = $this->diagnose('example.org')->assertOk();
        $active = self::checksById($response)['tlsa:25'];

        $this->assertSame(['missing', false, 'missing'], self::outcome($active));
        $this->assertSame(['role' => 'active', 'keyType' => null, 'daneFails' => true], $active['tlsa']);
        $this->assertSame([self::OTHER, self::RSA], $active['found']);
        $this->assertSame(1, $response->json('data.stateSummary.missing'));
        $this->assertSame(0, $response->json('data.summary.mismatch'));
    }

    public function test_the_active_record_among_several_published_records_is_ok(): void
    {
        $this->dns()->tlsaRecords(self::NAME, self::OTHER, strtoupper(self::tlsaDigest()));

        $active = $this->tlsaChecks()['tlsa:25'];

        $this->assertSame(['match', false, 'ok'], self::outcome($active));
        $this->assertSame([[self::OTHER, self::tlsaDigest()], false], [$active['found'], $active['tlsa']['daneFails']]);
    }

    public function test_the_other_acme_key_is_a_standby_record_after_the_active_one(): void
    {
        $this->acmeKeys();

        $response = $this->diagnose('example.org')->assertOk();
        $ids = array_column((array) $response->json('data.checks'), 'id');
        $checks = self::checksById($response);

        $this->assertSame(['a', 'ptr:ipv4', 'aaaa', 'ptr:ipv6', 'tlsa:25', 'tlsa-standby:25-rsa', 'mx'], array_slice($ids, 0, 7));
        $this->assertSame(['role' => 'active', 'keyType' => 'ecdsa', 'daneFails' => false], $checks['tlsa:25']['tlsa']);
        $this->assertSame([
            'id' => 'tlsa-standby:25-rsa', 'scope' => 'server', 'group' => 'server', 'recordName' => self::NAME, 'recordType' => 'TLSA',
            'status' => 'missing', 'state' => 'optional', 'optional' => true, 'expected' => self::RSA, 'found' => [self::tlsaDigest()],
            'guidance' => [], 'reason' => null, 'notes' => [], 'tlsa' => ['role' => 'standby', 'keyType' => 'rsa', 'daneFails' => false],
        ], $checks['tlsa-standby:25-rsa']);
        $this->assertSame(1, $this->dns()->lookupCount('TLSA'));
    }

    /**
     * What the host publishes, and the outcome of the active and of the standby record.
     *
     * @return array<string, array{list<string>, array{string, bool, string}, bool, array{string, bool, string}}>
     */
    public static function published(): array
    {
        return [
            'nothing' => [[], ['missing', true, 'optional'], false, ['missing', true, 'optional']],
            'the active record' => [['active'], ['match', false, 'ok'], false, ['missing', true, 'optional']],
            'both records' => [['active', 'standby'], ['match', false, 'ok'], false, ['match', true, 'ok']],
            'the standby record' => [['standby'], ['missing', false, 'missing'], true, ['match', true, 'ok']],
            'another record' => [['other'], ['missing', false, 'missing'], true, ['missing', true, 'optional']],
        ];
    }

    /**
     * @param  list<string>  $published
     * @param  array{string, bool, string}  $active
     * @param  array{string, bool, string}  $standby
     */
    #[DataProvider('published')]
    public function test_the_active_and_the_standby_record_by_what_the_host_publishes(array $published, array $active, bool $daneFails, array $standby): void
    {
        $this->acmeKeys();
        $records = ['active' => self::tlsaDigest(), 'standby' => self::RSA, 'other' => self::OTHER];
        $this->dns()->tlsaRecords(self::NAME, ...array_map(fn (string $which): string => $records[$which], $published));

        $checks = $this->tlsaChecks();

        $this->assertSame($active, self::outcome($checks['tlsa:25']));
        $this->assertSame($daneFails, $checks['tlsa:25']['tlsa']['daneFails']);
        $this->assertSame($standby, self::outcome($checks['tlsa-standby:25-rsa']));
        // A standby record never fails DANE.
        $this->assertFalse($checks['tlsa-standby:25-rsa']['tlsa']['daneFails']);
    }

    public function test_a_presented_key_that_is_none_of_the_acme_keys_has_no_key_type(): void
    {
        $this->acmeKeys(self::RSA, self::OTHER);

        $checks = $this->tlsaChecks();

        $this->assertSame(['tlsa:25', 'tlsa-standby:25-ecdsa', 'tlsa-standby:25-rsa'], array_keys($checks));
        $this->assertNull($checks['tlsa:25']['tlsa']['keyType']);
        $this->assertSame(['rsa', 'ecdsa'], [$checks['tlsa-standby:25-rsa']['tlsa']['keyType'], $checks['tlsa-standby:25-ecdsa']['tlsa']['keyType']]);
        $this->assertSame([self::RSA, self::OTHER], [$checks['tlsa-standby:25-rsa']['expected'], $checks['tlsa-standby:25-ecdsa']['expected']]);
    }

    public function test_unusable_acme_values_are_ignored_and_never_returned(): void
    {
        $this->redis()->hSet('ACME_TLSA', 'rsa', '3 1 1 marker-not-a-digest');
        $this->redis()->hSet('ACME_TLSA', 'ecdsa', '<script>marker</script>');
        $this->redis()->hSet('ACME_TLSA', 'marker field', self::RSA);
        $this->redis()->hSet('ACME_TLSA', 'sha512', '3 1 2 '.str_repeat('ab', 64));

        $response = $this->diagnose('example.org')->assertOk();

        $this->assertSame(['tlsa:25'], array_keys(array_filter(self::checksById($response), fn (array $check): bool => $check['recordType'] === 'TLSA')));
        $this->assertNull($response->json('data.checks.4.tlsa.keyType'));
        $this->assertStringNotContainsString('marker', (string) $response->getContent());
        $this->assertStringNotContainsString(substr(self::RSA, 6), (string) $response->getContent());
        $this->assertStringNotContainsString(str_repeat('ab', 64), (string) $response->getContent());
    }

    public function test_an_unreadable_certificate_is_not_verified_and_claims_no_dane_failure(): void
    {
        $this->acmeKeys();
        $this->smtp()->tlsCertificate(FakeSmtpProbe::tlsFailure('connect', 'timeout'));
        $this->dns()->tlsaRecords(self::NAME, self::RSA);

        $checks = $this->tlsaChecks();

        // Without the presented key, every ACME key is a standby record.
        $this->assertSame(['tlsa:25', 'tlsa-standby:25-ecdsa', 'tlsa-standby:25-rsa'], array_keys($checks));
        $active = $checks['tlsa:25'];
        $this->assertSame(['expectedUnknown', false, 'notVerified'], self::outcome($active));
        $this->assertSame([null, [self::RSA], 'certificateUnavailable'], [$active['expected'], $active['found'], $active['reason']['code']]);
        $this->assertSame(['role' => 'active', 'keyType' => null, 'daneFails' => false], $active['tlsa']);
        $this->assertSame(['match', true, 'ok'], self::outcome($checks['tlsa-standby:25-rsa']));
        $this->assertSame(['missing', true, 'optional'], self::outcome($checks['tlsa-standby:25-ecdsa']));
    }

    public function test_an_unreadable_certificate_without_published_records_stays_optional_but_not_verified(): void
    {
        $this->smtp()->tlsCertificate(FakeSmtpProbe::certificate(null));
        $this->dns()->tlsaRecords(self::NAME);

        $active = $this->tlsaChecks()['tlsa:25'];

        $this->assertSame(['expectedUnknown', true, 'notVerified'], self::outcome($active));
        $this->assertSame([[], false], [$active['found'], $active['tlsa']['daneFails']]);
    }

    public function test_a_failed_lookup_fails_every_tlsa_check_with_one_lookup(): void
    {
        $this->acmeKeys();
        $this->dns()->failing(self::NAME);

        $checks = $this->tlsaChecks();

        $this->assertSame(['lookupFailed', false, 'notVerified'], self::outcome($checks['tlsa:25']));
        $this->assertSame(['lookupFailed', true, 'notVerified'], self::outcome($checks['tlsa-standby:25-rsa']));
        foreach ($checks as $id => $check) {
            $this->assertSame(['lookupError', [], false], [$check['reason']['code'], $check['found'], $check['tlsa']['daneFails']], $id);
        }
        $this->assertSame(1, $this->dns()->lookupCount('TLSA'));
    }

    public function test_an_unavailable_store_leaves_the_tlsa_check_without_acme_facts(): void
    {
        $this->acmeKeys();
        $this->storeUnavailable();

        $checks = $this->tlsaChecks();

        $this->assertSame(['tlsa:25'], array_keys($checks));
        $this->assertSame(['role' => 'active', 'keyType' => null, 'daneFails' => false], $checks['tlsa:25']['tlsa']);
        $this->assertSame(['match', false, 'ok'], self::outcome($checks['tlsa:25']));
    }

    public function test_a_domain_administrator_learns_nothing_about_the_tlsa_records(): void
    {
        $this->acmeKeys();
        // The hash is not even read for a domain administrator.
        $this->app->instance(AcmeTlsaRecords::class, new class($this->app->make(SharedStore::class)) extends AcmeTlsaRecords
        {
            public function read(): array
            {
                Assert::fail('ACME_TLSA was read for a caller without the server-wide checks.');
            }
        });
        $this->mailcow()->domainAdmin('reseller', ['example.org']);
        $this->signInAs('reseller', Role::DomainAdmin);

        $response = $this->diagnose('example.org')->assertOk()->assertJsonPath('data.serverChecksIncluded', false);
        $checks = (array) $response->json('data.checks');

        $this->assertSame(['mailDelivery', 'clientSetup'], array_values(array_unique(array_column($checks, 'group'))));
        $this->assertSame(['domain'], array_values(array_unique(array_column($checks, 'scope'))));
        $this->assertSame([], array_values(array_filter(array_column($checks, 'tlsa'))));
        $this->assertSame([], array_values(array_filter(array_column($checks, 'id'), fn (string $id): bool => str_starts_with($id, 'tlsa'))));
        $this->assertSame(count($checks), array_sum((array) $response->json('data.stateSummary')));
        foreach ([substr(self::RSA, 6), substr(self::tlsaDigest(), 6), 'TLSA', '_25._tcp', 'ACME', 'acme', 'standby', 'rsa', 'ecdsa'] as $fact) {
            $this->assertStringNotContainsString($fact, (string) $response->getContent());
        }
        $this->dns()->assertNotQueried('TLSA');
        $this->assertSame([], $this->smtp()->requests());
    }

    public function test_the_zone_file_carries_both_tlsa_records_of_a_host_inside_the_name(): void
    {
        $this->acmeKeys();

        $zone = (string) $this->diagnose('example.org')->assertOk()->json('data.zoneFile');
        $lines = explode("\n", trim($zone));

        $this->assertSame([
            '$ORIGIN example.org.',
            self::HOST.".\tIN\tA\t".self::IPV4,
            self::HOST.".\tIN\tAAAA\t2001:0db8:0000:0000:0000:0000:0000:0010",
            self::NAME.".\tIN\tTLSA\t".self::tlsaDigest(),
            self::NAME.".\tIN\tTLSA\t".self::RSA,
            "example.org.\tIN\tMX\t10 ".self::HOST.'.',
        ], array_slice($lines, 0, 6));
        $this->assertStringNotContainsString('arpa', $zone);

        $file = (string) tempnam(sys_get_temp_dir(), 'zone');
        file_put_contents($file, "\$TTL 3600\nexample.org. IN SOA ns1.example.net. hostmaster.example.org. 1 3600 600 86400 3600\nexample.org. IN NS ns1.example.net.\n".$zone);
        $process = new Process(['named-checkzone', '-i', 'local', 'example.org', $file]);
        $process->run();
        @unlink($file);

        $this->assertTrue($process->isSuccessful(), $process->getOutput().$process->getErrorOutput()."\n".$zone);
    }

    public function test_the_zone_file_of_a_name_that_does_not_contain_the_host_has_no_server_records(): void
    {
        $this->acmeKeys();
        $this->healthyDomain('other.example');

        $zone = (string) $this->diagnose('other.example')->assertOk()->json('data.zoneFile');

        $this->assertStringStartsWith("\$ORIGIN other.example.\nother.example.\tIN\tMX\t10 ".self::HOST.".\n", $zone);
        $this->assertStringNotContainsString('TLSA', $zone);
        $this->assertStringNotContainsString("\tIN\tA\t", $zone);
    }
}
