<?php

namespace App\Services\DnsDiagnostics;

use App\Clients\SharedStore\SharedStore;
use App\Clients\SharedStore\SharedStoreUnavailable;
use Redis;

/**
 * The TLSA records of the keys of mailcow's ACME client (feature 015, legacy dns_diagnostics.php
 * 99-101): the Redis hash `ACME_TLSA`, which the ACME container of mailcow 2026-12 writes for the
 * server certificate (acme/functions.sh 221-227: field `rsa` and `ecdsa`, value
 * `3 1 1 <SHA-256 hex of the public key>`) and deletes when it does not manage the certificate.
 * mailcow 2026-11 never writes it.
 *
 * Read on every run, never cached. Only a field that is a key type (the contract's pattern) with a
 * value that is exactly such a record is used; anything else is ignored and never returned. Without
 * the hash, or when the shared store cannot be read, there are no records: the run then has no
 * standby record and no key type, as on mailcow 2026-11.
 *
 * The records come sorted by key type. Legacy lists them as Redis returns the hash, which is no
 * stable order: the values are longer than a compact hash keeps, so the order follows the hash
 * seed of the Redis process.
 */
class AcmeTlsaRecords
{
    public const HASH = 'ACME_TLSA';

    public function __construct(private readonly SharedStore $store) {}

    /**
     * @return array<string, string> key type => record in comparison form, sorted by key type
     */
    public function read(): array
    {
        try {
            $stored = $this->store->run(fn (Redis $redis): mixed => $redis->hGetAll(self::HASH));
        } catch (SharedStoreUnavailable) {
            return [];
        }

        $records = [];

        foreach (is_array($stored) ? $stored : [] as $keyType => $record) {
            $keyType = (string) $keyType;

            if (preg_match('/^[a-z0-9]{1,16}$/D', $keyType) === 1 && preg_match('/^3 1 1 [0-9a-f]{64}$/Di', $record) === 1) {
                $records[$keyType] = strtolower($record);
            }
        }

        ksort($records, SORT_STRING);

        return $records;
    }
}
