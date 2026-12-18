<?php

namespace Tests\Unit\DnsDiagnostics;

use App\Services\DnsDiagnostics\DnsCheckGroup;
use App\Services\DnsDiagnostics\DnsCheckResult;
use App\Services\DnsDiagnostics\DnsCheckState;
use App\Services\DnsDiagnostics\DnsCheckTlsa;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Feature 015 (mailcow 2026-12, legacy dns_diagnostics.php 299-315 and 456-462): the group and the
 * state of a check as mailcow's rewritten DNS check presents them. The state follows from the
 * status and the optional flag; the group from the record type and name.
 */
class DnsCheckStateTest extends TestCase
{
    /**
     * @return array<string, array{string, bool, string}>
     */
    public static function checkStates(): array
    {
        return [
            'match' => ['match', false, 'ok'],
            'match of an optional record' => ['match', true, 'ok'],
            'informational' => ['informational', true, 'ok'],
            'informational of a needed record' => ['informational', false, 'ok'],
            'mismatch' => ['mismatch', false, 'different'],
            'mismatch of an optional record stays different' => ['mismatch', true, 'different'],
            'missing' => ['missing', false, 'missing'],
            'missing optional record' => ['missing', true, 'optional'],
            'lookup failed' => ['lookupFailed', false, 'notVerified'],
            'lookup failed of an optional record' => ['lookupFailed', true, 'notVerified'],
            'expected value unknown' => ['expectedUnknown', false, 'notVerified'],
            'expected value unknown of an optional record' => ['expectedUnknown', true, 'notVerified'],
        ];
    }

    #[DataProvider('checkStates')]
    public function test_the_state_follows_from_the_status_and_the_optional_flag(string $status, bool $optional, string $state): void
    {
        $this->assertSame($state, DnsCheckState::of($status, $optional));
        $this->assertContains($state, DnsCheckState::STATES);
    }

    public function test_every_status_has_a_state(): void
    {
        foreach (DnsCheckResult::STATUSES as $status) {
            $this->assertContains(DnsCheckState::of($status, false), DnsCheckState::STATES, $status);
        }

        $this->assertSame(['ok', 'missing', 'different', 'optional', 'notVerified'], DnsCheckState::STATES);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function recordGroups(): array
    {
        return [
            'A' => ['A', 'mail.example.org', 'server'],
            'AAAA' => ['AAAA', 'mail.example.org', 'server'],
            'PTR' => ['PTR', '10.2.0.192.in-addr.arpa', 'server'],
            'TLSA' => ['TLSA', '_25._tcp.mail.example.org', 'server'],
            'MX' => ['MX', 'example.org', 'mailDelivery'],
            'MTA-STS host' => ['CNAME', 'mta-sts.example.org', 'mailDelivery'],
            'TXT' => ['TXT', '_dmarc.example.org', 'mailDelivery'],
            'autodiscover' => ['CNAME', 'autodiscover.example.org', 'clientSetup'],
            'autoconfig' => ['CNAME', 'autoconfig.example.org', 'clientSetup'],
            'autodiscover of a domain named mta-sts' => ['CNAME', 'autodiscover.mta-sts.example', 'clientSetup'],
            'SRV' => ['SRV', '_imaps._tcp.example.org', 'clientSetup'],
        ];
    }

    #[DataProvider('recordGroups')]
    public function test_the_group_follows_from_the_record_type_and_name(string $type, string $name, string $group): void
    {
        $this->assertSame($group, DnsCheckGroup::of($type, $name));
    }

    public function test_the_groups_in_mailcow_s_order(): void
    {
        $this->assertSame(['server', 'mailDelivery', 'clientSetup'], DnsCheckGroup::ORDER);
    }

    public function test_a_check_carries_its_group_state_and_tlsa_role(): void
    {
        $check = new DnsCheckResult('tlsa:25', 'server', '_25._tcp.mail.example.org', 'TLSA', 'missing', false, '3 1 1 ab', ['3 1 1 cd'], [], null, [], new DnsCheckTlsa('active', 'ecdsa', true));

        $this->assertSame([
            'id' => 'tlsa:25', 'scope' => 'server', 'group' => 'server', 'recordName' => '_25._tcp.mail.example.org', 'recordType' => 'TLSA',
            'status' => 'missing', 'state' => 'missing', 'optional' => false, 'expected' => '3 1 1 ab', 'found' => ['3 1 1 cd'],
            'guidance' => [], 'reason' => null, 'notes' => [], 'tlsa' => ['role' => 'active', 'keyType' => 'ecdsa', 'daneFails' => true],
        ], $check->toArray());

        $mx = new DnsCheckResult('mx', 'domain', 'example.org', 'MX', 'match', false, 'mail.example.org', ['mail.example.org'], [], null, []);

        $this->assertSame(['mailDelivery', 'ok', null], [$mx->toArray()['group'], $mx->toArray()['state'], $mx->toArray()['tlsa']]);
        $this->assertSame(['role' => 'standby', 'keyType' => 'rsa', 'daneFails' => false], (new DnsCheckTlsa('standby', 'rsa'))->toArray());
    }
}
