<?php

namespace App\Services\ServiceSettings;

use Carbon\CarbonImmutable;

/**
 * The status of a service (contract `ServiceStatus`, feature 015) from the answer of
 * `mailcow-pm status` (Supervisor.status()) and, for acme, the output of its status command
 * (acme-status.py).
 *
 * The answer comes from another container, so nothing in it is trusted to have its form: every
 * member is read by type, text is bounded, and what has another form is left out. The reported
 * values of the settings are not part of the status; they never leave ServiceSettingsPresenter.
 */
class ServiceStatusPresenter
{
    public const UNKNOWN_FORM = 'The service reported its status in a form this API does not know.';

    private const TEXT_MAX = 1000;

    /**
     * @param  array<string, mixed>|null  $status  null when the process manager did not answer
     * @return array<string, mixed>
     */
    public function present(ServiceDescription $description, ?array $status, CarbonImmutable $now): array
    {
        $data = [
            'service' => $description->service,
            'containerName' => $description->containerName(),
            'reachable' => $status !== null,
            'collectedAt' => $now->utc()->format('Y-m-d\TH:i:s\Z'),
        ];

        if ($status === null) {
            return $data + ['startedAt' => null, 'ready' => null, 'settingsLoadedAt' => null, 'settingsError' => null, 'jobs' => [], 'statusError' => null, 'acme' => null];
        }

        $own = $status['service_status'] ?? null;
        $error = is_array($own) && is_string($own['error'] ?? null) ? self::text($own['error']) : null;
        $acme = null;

        if ($description->service === 'acme' && $error === null) {
            $acme = is_array($own) ? self::acme($own) : null;
            $error = $acme === null ? self::UNKNOWN_FORM : null;
        }

        return $data + [
            'startedAt' => self::time($status['started'] ?? null),
            'ready' => is_bool($status['ready'] ?? null) ? $status['ready'] : null,
            'settingsLoadedAt' => self::time($status['settings_loaded'] ?? null),
            'settingsError' => is_string($status['settings_error'] ?? null) ? self::text($status['settings_error']) : null,
            'jobs' => self::jobs($status['jobs'] ?? null),
            'statusError' => $error,
            'acme' => $acme,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function jobs(mixed $jobs): array
    {
        $list = [];

        foreach (is_array($jobs) ? $jobs : [] as $name => $job) {
            if (! is_string($name) || preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $name) !== 1 || ! is_array($job)
                || ! in_array($job['state'] ?? null, ['running', 'waiting', 'idle'], true)) {
                continue;
            }

            $list[] = [
                'name' => $name,
                'state' => $job['state'],
                'runs' => is_int($job['runs'] ?? null) && $job['runs'] >= 0 ? $job['runs'] : 0,
                'lastStartedAt' => self::time($job['last_start'] ?? null),
                'lastEndedAt' => self::time($job['last_end'] ?? null),
                'lastExitCode' => is_int($job['last_exit'] ?? null) ? $job['last_exit'] : null,
                'nextRunAt' => self::time($job['next_run'] ?? null),
            ];
        }

        usort($list, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $list;
    }

    /**
     * The output of acme-status.py, null when its main members have another form.
     *
     * @param  array<mixed>  $status
     * @return array<string, mixed>|null
     */
    private static function acme(array $status): ?array
    {
        $tlsa = $status['tlsa'] ?? null;

        if (! is_string($status['mailcow_hostname'] ?? null) || ! is_string($status['acme_server'] ?? null)
            || ! in_array($status['key_type'] ?? null, ['rsa', 'ecdsa'], true) || ! is_array($status['certificates'] ?? null) || ! is_array($tlsa)) {
            return null;
        }

        $folders = [];

        foreach ($status['certificates'] as $folder) {
            if (! is_array($folder) || ! is_string($folder['name'] ?? null)) {
                continue;
            }

            $certificates = [];

            foreach (is_array($folder['certificates'] ?? null) ? $folder['certificates'] : [] as $certificate) {
                $type = is_array($certificate) && is_string($certificate['type'] ?? null) ? strtolower($certificate['type']) : null;

                if (is_array($certificate) && in_array($type, ['rsa', 'ecdsa'], true)) {
                    $certificates[] = [
                        'keyType' => $type,
                        'notAfter' => self::time($certificate['not_after'] ?? null),
                        'renewAt' => self::time($certificate['renew_at'] ?? null),
                        'issuer' => is_string($certificate['issuer'] ?? null) ? self::text($certificate['issuer']) : null,
                        'acmeServerUrl' => is_string($certificate['acme_server'] ?? null) ? self::text($certificate['acme_server']) : null,
                    ];
                }
            }

            $folders[] = [
                'name' => self::text($folder['name']),
                'domains' => self::strings($folder['domains'] ?? null),
                'server' => ($folder['server'] ?? null) === true,
                'certificates' => $certificates,
            ];
        }

        $authorities = [];

        foreach (is_array($status['ca_certificates'] ?? null) ? $status['ca_certificates'] : [] as $certificate) {
            $source = is_array($certificate) ? ['ui' => 'interface', 'file' => 'file'][is_string($certificate['source'] ?? null) ? $certificate['source'] : ''] ?? null : null;

            if (is_array($certificate) && $source !== null) {
                $authorities[] = [
                    'subject' => is_string($certificate['subject'] ?? null) ? self::text($certificate['subject']) : null,
                    'notAfter' => self::time($certificate['not_after'] ?? null),
                    'source' => $source,
                ];
            }
        }

        $keys = is_array($tlsa['keys'] ?? null) ? $tlsa['keys'] : [];
        $names = is_array($status['dns_credentials'] ?? null) ? $status['dns_credentials'] : [];

        return [
            'hostname' => self::text($status['mailcow_hostname']),
            // As the classic interface reads SKIP_LETS_ENCRYPT.
            'skipLetsEncrypt' => is_string($status['skip_lets_encrypt'] ?? null) && preg_match('/^(y|yes)$/i', $status['skip_lets_encrypt']) === 1,
            'acmeServerUrl' => self::text($status['acme_server']),
            'keyType' => $status['key_type'],
            'certificates' => $folders,
            'tlsa' => [
                'host' => is_string($tlsa['host'] ?? null) ? self::text($tlsa['host']) : '',
                'records' => self::strings($tlsa['records'] ?? null),
                'keys' => [
                    'rsa' => is_string($keys['rsa'] ?? null) ? self::text($keys['rsa']) : null,
                    'ecdsa' => is_string($keys['ecdsa'] ?? null) ? self::text($keys['ecdsa']) : null,
                ],
            ],
            'caCertificates' => $authorities,
            'dnsCredentials' => ['file' => self::strings($names['file'] ?? null), 'interface' => self::strings($names['ui'] ?? null)],
        ];
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $values): array
    {
        return array_values(array_map(self::text(...), array_filter(is_array($values) ? $values : [], 'is_string')));
    }

    /** Seconds since the epoch as RFC 3339 in UTC, null for anything else. */
    private static function time(mixed $seconds): ?string
    {
        if (! is_int($seconds) && ! is_float($seconds)) {
            return null;
        }

        return $seconds > 0 && $seconds < 253402300800 ? CarbonImmutable::createFromTimestampUTC((int) $seconds)->format('Y-m-d\TH:i:s\Z') : null;
    }

    private static function text(string $text): string
    {
        return mb_substr($text, 0, self::TEXT_MAX);
    }
}
