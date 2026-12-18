<?php

namespace Tests\Feature\DnsDiagnostics;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Dkim\DkimFixtures;
use Tests\Support\Dns\FakeDnsResolver;
use Tests\Support\DnsDiagnostics\DiagnosticsTestHelpers;
use Tests\TestCase;

/**
 * Feature 015 (mailcow 2026-12, legacy dns_diagnostics.php 317-433 and 456-462): the state of every
 * record as mailcow's rewritten DNS check decides it, the groups in mailcow's order, and the count
 * summary. One case per cell of the decision table: nothing found, the expected record found,
 * something else found.
 */
class DnsDiagnosticsStatesTest extends TestCase
{
    use DiagnosticsTestHelpers;

    private const POLICY = '20261018123000';

    protected function setUp(): void
    {
        parent::setUp();

        config(['restv2.mailcow_ports.IMAPS_PORT' => 10993]);
        $this->mailcow()->domain('example.org');
        $this->mailcow()->dkimKey('example.org', 'dkim', 1024);
        $this->mailcow()->mtaSts('example.org', id: self::POLICY);
        $this->server();
        $this->healthyServer();
        $this->healthyDomain('example.org', DkimFixtures::RSA_1024_PUBLIC, self::POLICY);
        $this->dns()->srvRecords('_imaps._tcp.example.org', [[self::HOST, 10993]]);
        $this->asAdmin();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function runChecks(): array
    {
        return self::checksById($this->diagnose('example.org')->assertOk());
    }

    /**
     * Each case: the check, what the zone publishes instead of the healthy records, and the
     * expected status, optional flag and state.
     *
     * @return array<string, array{string, Closure(FakeDnsResolver): mixed, string, bool, string}>
     */
    public static function decisionTable(): array
    {
        $key = DkimFixtures::RSA_1024_PUBLIC;
        $healthy = static fn (FakeDnsResolver $dns): null => null;

        return [
            // Server.
            'A: nothing' => ['a', static fn (FakeDnsResolver $dns) => $dns->aRecords(self::HOST), 'missing', false, 'missing'],
            'A: expected' => ['a', $healthy, 'match', false, 'ok'],
            'A: another address' => ['a', static fn (FakeDnsResolver $dns) => $dns->aRecords(self::HOST, '192.0.2.99'), 'mismatch', false, 'different'],
            'A: the host name is an alias' => ['a', static fn (FakeDnsResolver $dns) => $dns->cnameRecords(self::HOST, 'edge.example.net'), 'mismatch', false, 'different'],
            'AAAA: nothing' => ['aaaa', static fn (FakeDnsResolver $dns) => $dns->aaaaRecords(self::HOST), 'missing', false, 'missing'],
            'AAAA: expected' => ['aaaa', $healthy, 'match', false, 'ok'],
            'AAAA: another address' => ['aaaa', static fn (FakeDnsResolver $dns) => $dns->aaaaRecords(self::HOST, '2001:db8::99'), 'mismatch', false, 'different'],
            'PTR IPv4: nothing' => ['ptr:ipv4', static fn (FakeDnsResolver $dns) => $dns->ptrRecords('10.2.0.192.in-addr.arpa'), 'missing', false, 'missing'],
            'PTR IPv4: expected' => ['ptr:ipv4', $healthy, 'match', false, 'ok'],
            'PTR IPv4: another name' => ['ptr:ipv4', static fn (FakeDnsResolver $dns) => $dns->ptrRecords('10.2.0.192.in-addr.arpa', 'host.provider.example'), 'mismatch', false, 'different'],
            'PTR IPv6: nothing' => ['ptr:ipv6', static fn (FakeDnsResolver $dns) => $dns->ptrRecords(self::IPV6_PTR), 'missing', false, 'missing'],
            'PTR IPv6: expected' => ['ptr:ipv6', $healthy, 'match', false, 'ok'],
            'PTR IPv6: another name' => ['ptr:ipv6', static fn (FakeDnsResolver $dns) => $dns->ptrRecords(self::IPV6_PTR, 'host.provider.example'), 'mismatch', false, 'different'],

            // Mail delivery.
            'MX: nothing' => ['mx', static fn (FakeDnsResolver $dns) => $dns->mxRecords('example.org', []), 'missing', false, 'missing'],
            'MX: expected' => ['mx', $healthy, 'match', false, 'ok'],
            'MX: another host' => ['mx', static fn (FakeDnsResolver $dns) => $dns->mxRecords('example.org', ['mx.other.example' => 10]), 'mismatch', false, 'different'],
            'MX: lookup failed' => ['mx', static fn (FakeDnsResolver $dns) => $dns->failing('example.org', 'MX'), 'lookupFailed', false, 'notVerified'],
            'MTA-STS host: nothing' => ['mta-sts', static fn (FakeDnsResolver $dns) => $dns->cnameRecords('mta-sts.example.org'), 'missing', false, 'missing'],
            'MTA-STS host: expected' => ['mta-sts', $healthy, 'match', false, 'ok'],
            'MTA-STS host: another target' => ['mta-sts', static fn (FakeDnsResolver $dns) => $dns->cnameRecords('mta-sts.example.org', 'other.example'), 'mismatch', false, 'different'],
            'MTA-STS record: nothing' => ['mta-sts-record', static fn (FakeDnsResolver $dns) => $dns->txtRecords('_mta-sts.example.org'), 'missing', false, 'missing'],
            'MTA-STS record: expected' => ['mta-sts-record', $healthy, 'match', false, 'ok'],
            'MTA-STS record: another identifier' => ['mta-sts-record', static fn (FakeDnsResolver $dns) => $dns->txtRecords('_mta-sts.example.org', 'v=STSv1;id=1;'), 'mismatch', false, 'different'],
            // mailcow does not mark TLS reporting as optional: without a record it is missing.
            'TLS reporting: nothing' => ['tls-rpt', static fn (FakeDnsResolver $dns) => $dns->txtRecords('_smtp._tls.example.org'), 'missing', false, 'missing'],
            'TLS reporting: a record' => ['tls-rpt', $healthy, 'informational', false, 'ok'],
            'SPF: nothing' => ['spf', static fn (FakeDnsResolver $dns) => $dns->txtRecords('example.org'), 'missing', true, 'optional'],
            'SPF: authorises the server' => ['spf', $healthy, 'match', true, 'ok'],
            'SPF: does not authorise the server' => ['spf', static fn (FakeDnsResolver $dns) => $dns->txtRecords('example.org', 'v=spf1 ip4:198.51.100.1 -all'), 'mismatch', true, 'different'],
            'DMARC: nothing' => ['dmarc', static fn (FakeDnsResolver $dns) => $dns->txtRecords('_dmarc.example.org'), 'missing', true, 'optional'],
            'DMARC: a record' => ['dmarc', $healthy, 'informational', true, 'ok'],
            'DKIM: nothing' => ['dkim:dkim', static fn (FakeDnsResolver $dns) => $dns->txtRecords('dkim._domainkey.example.org'), 'missing', false, 'missing'],
            'DKIM: expected' => ['dkim:dkim', $healthy, 'match', false, 'ok'],
            // Only `p=` decides: other tags are optional and their order is free.
            'DKIM: the key alone' => ['dkim:dkim', static fn (FakeDnsResolver $dns) => $dns->txtRecords('dkim._domainkey.example.org', 'v=DKIM1; p='.$key), 'match', false, 'ok'],
            'DKIM: other tags in another order' => ['dkim:dkim', static fn (FakeDnsResolver $dns) => $dns->txtRecords('dkim._domainkey.example.org', 'v=DKIM1; h=sha256; p='.substr($key, 0, 40).' '.substr($key, 40).'; t=y; k=rsa'), 'match', false, 'ok'],
            'DKIM: another key' => ['dkim:dkim', static fn (FakeDnsResolver $dns) => $dns->txtRecords('dkim._domainkey.example.org', 'v=DKIM1;k=rsa;t=s;s=email;p='.DkimFixtures::RSA_2048_PUBLIC), 'mismatch', false, 'different'],

            // Client setup.
            'autodiscover: nothing' => ['autodiscover', static fn (FakeDnsResolver $dns) => $dns->cnameRecords('autodiscover.example.org'), 'missing', false, 'missing'],
            'autodiscover: expected' => ['autodiscover', $healthy, 'match', false, 'ok'],
            'autodiscover: another target' => ['autodiscover', static fn (FakeDnsResolver $dns) => $dns->cnameRecords('autodiscover.example.org', 'other.example'), 'mismatch', false, 'different'],
            'autodiscover: the host name\'s addresses' => ['autodiscover', static fn (FakeDnsResolver $dns) => $dns->cnameRecords('autodiscover.example.org')->aRecords('autodiscover.example.org', self::IPV4)->aaaaRecords('autodiscover.example.org', self::IPV6), 'match', false, 'ok'],
            'autodiscover: other addresses' => ['autodiscover', static fn (FakeDnsResolver $dns) => $dns->cnameRecords('autodiscover.example.org')->aRecords('autodiscover.example.org', '192.0.2.99'), 'mismatch', false, 'different'],
            'autodiscover service: nothing' => ['srv:autodiscover', static fn (FakeDnsResolver $dns) => $dns->srvRecords('_autodiscover._tcp.example.org', []), 'missing', false, 'missing'],
            'autodiscover service: expected' => ['srv:autodiscover', $healthy, 'match', false, 'ok'],
            'autodiscover service: another port' => ['srv:autodiscover', static fn (FakeDnsResolver $dns) => $dns->srvRecords('_autodiscover._tcp.example.org', [[self::HOST, 8443]]), 'mismatch', false, 'different'],
            'autoconfig: nothing' => ['autoconfig', static fn (FakeDnsResolver $dns) => $dns->cnameRecords('autoconfig.example.org'), 'missing', false, 'missing'],
            'autoconfig: expected' => ['autoconfig', $healthy, 'match', false, 'ok'],
            'autoconfig: another target' => ['autoconfig', static fn (FakeDnsResolver $dns) => $dns->cnameRecords('autoconfig.example.org', 'other.example'), 'mismatch', false, 'different'],
            'service record: nothing' => ['srv:imaps', static fn (FakeDnsResolver $dns) => $dns->srvRecords('_imaps._tcp.example.org', []), 'missing', false, 'missing'],
            'service record: expected' => ['srv:imaps', $healthy, 'match', false, 'ok'],
            'service record: another port' => ['srv:imaps', static fn (FakeDnsResolver $dns) => $dns->srvRecords('_imaps._tcp.example.org', [[self::HOST, 993]]), 'mismatch', false, 'different'],
            'service record: a null record for POP3' => ['srv:pop3', static fn (FakeDnsResolver $dns) => $dns->srvRecords('_pop3._tcp.example.org', [['.', 0]]), 'match', false, 'ok'],
        ];
    }

    /**
     * @param  Closure(FakeDnsResolver): mixed  $zone
     */
    #[DataProvider('decisionTable')]
    public function test_the_state_of_each_record(string $id, Closure $zone, string $status, bool $optional, string $state): void
    {
        $zone($this->dns());

        $check = $this->runChecks()[$id];

        $this->assertSame([$status, $optional, $state], [$check['status'], $check['optional'], $check['state']], json_encode($check) ?: '');
        $this->assertNull($check['tlsa']);
    }

    public function test_spf_is_ok_for_a_server_without_ipv6_that_authorises_its_ipv4_address(): void
    {
        $this->server(null);
        $this->dns()->txtRecords('example.org', 'v=spf1 ip4:'.self::IPV4.' -all');

        $spf = $this->runChecks()['spf'];

        $this->assertSame(['match', true, 'ok'], [$spf['status'], $spf['optional'], $spf['state']]);
    }

    public function test_a_check_whose_expected_value_is_unknown_is_not_verified(): void
    {
        $this->storeUnavailable();

        $dkim = $this->runChecks()['dkim'];

        $this->assertSame(['expectedUnknown', false, 'notVerified', 'mailDelivery'], [$dkim['status'], $dkim['optional'], $dkim['state'], $dkim['group']]);
    }

    public function test_the_checks_by_group_in_mailcow_s_order(): void
    {
        $response = $this->diagnose('example.org')->assertOk();

        $this->assertSame([
            'a' => 'server', 'ptr:ipv4' => 'server', 'aaaa' => 'server', 'ptr:ipv6' => 'server', 'tlsa:25' => 'server',
            'mx' => 'mailDelivery', 'mta-sts' => 'mailDelivery', 'mta-sts-record' => 'mailDelivery', 'tls-rpt' => 'mailDelivery',
            'spf' => 'mailDelivery', 'dmarc' => 'mailDelivery', 'dkim:dkim' => 'mailDelivery',
            'autodiscover' => 'clientSetup', 'srv:autodiscover' => 'clientSetup', 'autoconfig' => 'clientSetup', 'srv:imaps' => 'clientSetup',
        ], array_column((array) $response->json('data.checks'), 'group', 'id'));

        foreach ((array) $response->json('data.checks') as $check) {
            $this->assertSame($check['group'] === 'server' ? 'server' : 'domain', $check['scope'], $check['id']);
        }
    }

    public function test_the_count_summary_counts_the_checks_per_state(): void
    {
        $this->dns()
            ->mxRecords('example.org', [])                                  // missing
            ->txtRecords('_smtp._tls.example.org')                           // missing
            ->cnameRecords('autoconfig.example.org', 'other.example')        // different
            ->txtRecords('example.org', 'v=spf1 ip4:198.51.100.1 -all')      // different
            ->txtRecords('_dmarc.example.org')                               // optional
            ->tlsaRecords('_25._tcp.'.self::HOST)                            // optional
            ->failing('_autodiscover._tcp.example.org', 'SRV');              // not verified

        $response = $this->diagnose('example.org')->assertOk();
        $checks = (array) $response->json('data.checks');

        $this->assertSame(['ok' => 9, 'missing' => 2, 'different' => 2, 'optional' => 2, 'notVerified' => 1], $response->json('data.stateSummary'));
        $this->assertSame(count($checks), array_sum((array) $response->json('data.stateSummary')));
        $this->assertEquals(array_count_values(array_column($checks, 'state')), $response->json('data.stateSummary'));
        $this->assertSame(count($checks), array_sum((array) $response->json('data.summary')));
    }

    public function test_a_healthy_domain_counts_every_check_as_ok(): void
    {
        $this->diagnose('example.org')->assertOk()
            ->assertJsonPath('data.stateSummary', ['ok' => 16, 'missing' => 0, 'different' => 0, 'optional' => 0, 'notVerified' => 0]);
    }
}
