<?php

namespace App\Services\DnsDiagnostics;

/**
 * The group of a record check (contract `DnsCheckGroup`, feature 015), as mailcow's DNS check
 * groups its records since 2026-12 (legacy dns_diagnostics.php 299-315): the server-wide records
 * (A, AAAA, PTR, TLSA), what mail delivery needs, and what mail clients use to find their settings
 * (SRV, and every CNAME but the MTA-STS host). mailcow lists the groups in this order.
 */
final class DnsCheckGroup
{
    public const SERVER = 'server';

    public const MAIL_DELIVERY = 'mailDelivery';

    public const CLIENT_SETUP = 'clientSetup';

    public const ORDER = [self::SERVER, self::MAIL_DELIVERY, self::CLIENT_SETUP];

    public static function of(string $recordType, string $recordName): string
    {
        return match (true) {
            in_array($recordType, ['A', 'AAAA', 'PTR', 'TLSA'], true) => self::SERVER,
            $recordType === 'SRV', $recordType === 'CNAME' && ! str_starts_with($recordName, 'mta-sts.') => self::CLIENT_SETUP,
            default => self::MAIL_DELIVERY,
        };
    }
}
