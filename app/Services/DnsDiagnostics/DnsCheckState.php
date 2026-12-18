<?php

namespace App\Services\DnsDiagnostics;

/**
 * The state of a record check (contract `DnsCheckState`, feature 015), as mailcow's DNS check
 * presents it since 2026-12 (legacy dns_diagnostics.php 456-462: OK, Missing, Different, Optional).
 * It follows from the status and the optional flag. `notVerified` is the API's own: legacy has no
 * state for a lookup that failed or an expected value it could not determine.
 */
final class DnsCheckState
{
    public const OK = 'ok';

    public const MISSING = 'missing';

    public const DIFFERENT = 'different';

    public const OPTIONAL = 'optional';

    public const NOT_VERIFIED = 'notVerified';

    public const STATES = [self::OK, self::MISSING, self::DIFFERENT, self::OPTIONAL, self::NOT_VERIFIED];

    public static function of(string $status, bool $optional): string
    {
        return match ($status) {
            DnsCheckResult::MATCH, DnsCheckResult::INFORMATIONAL => self::OK,
            DnsCheckResult::MISMATCH => self::DIFFERENT,
            DnsCheckResult::MISSING => $optional ? self::OPTIONAL : self::MISSING,
            default => self::NOT_VERIFIED,
        };
    }
}
