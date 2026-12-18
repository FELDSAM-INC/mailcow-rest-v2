<?php

namespace Tests\Unit\DnsDiagnostics;

use App\Services\DnsDiagnostics\AcmeTlsaRecords;
use Illuminate\Support\Facades\Redis;
use Tests\Support\Redis\UnavailableSharedStore;
use Tests\TestCase;

/**
 * Feature 015 (mailcow 2026-12, legacy dns_diagnostics.php 99-101, acme/functions.sh 221-227): the
 * TLSA records of the ACME client's keys, read from mailcow's Redis hash `ACME_TLSA` (field: the key
 * type, value: `3 1 1 <SHA-256 hex>`). mailcow 2026-11 never writes the hash, and the ACME client
 * deletes it when it does not manage the certificate; anything else than a usable record is ignored.
 */
class AcmeTlsaRecordsTest extends TestCase
{
    private const RSA = '3 1 1 1111111111111111111111111111111111111111111111111111111111111111';

    private const ECDSA = '3 1 1 2222222222222222222222222222222222222222222222222222222222222222';

    /**
     * @return array<string, string>
     */
    private function read(): array
    {
        return $this->app->make(AcmeTlsaRecords::class)->read();
    }

    private function store(string $field, string $value): void
    {
        Redis::connection('mailcow')->client()->hSet('ACME_TLSA', $field, $value);
    }

    public function test_without_the_hash_there_are_no_records(): void
    {
        $this->assertSame([], $this->read());
    }

    public function test_the_records_sorted_by_key_type(): void
    {
        // Redis returns such a hash in the order of its hash seed, not as written.
        $this->store('rsa', self::RSA);
        $this->store('ecdsa', self::ECDSA);
        $this->store('ed25519', '3 1 1 '.str_repeat('33', 32));

        $this->assertSame(['ecdsa' => self::ECDSA, 'ed25519' => '3 1 1 '.str_repeat('33', 32), 'rsa' => self::RSA], $this->read());
    }

    public function test_the_hex_data_is_given_in_lower_case(): void
    {
        $this->store('ecdsa', '3 1 1 '.str_repeat('AB', 32));

        $this->assertSame(['ecdsa' => '3 1 1 '.str_repeat('ab', 32)], $this->read());
    }

    public function test_values_that_are_not_a_digest_record_are_ignored(): void
    {
        $this->store('rsa', self::RSA);
        $this->store('short', '3 1 1 abcdef');
        $this->store('long', self::RSA.'00');
        $this->store('other', '2 0 1 '.str_repeat('ab', 32));
        $this->store('nothex', '3 1 1 '.str_repeat('zz', 32));
        $this->store('lines', self::ECDSA."\n3 1 1 ".str_repeat('cd', 32));
        $this->store('markup', '3 1 1 <script>alert(1)</script>');
        $this->store('empty', '');

        $this->assertSame(['rsa' => self::RSA], $this->read());
    }

    public function test_fields_that_are_not_a_key_type_are_ignored(): void
    {
        $this->store('ecdsa', self::ECDSA);
        $this->store('RSA', self::RSA);
        $this->store('rsa key', self::RSA);
        $this->store('rsa:2048', self::RSA);
        $this->store(str_repeat('a', 17), self::RSA);
        $this->store('', self::RSA);

        $this->assertSame(['ecdsa' => self::ECDSA], $this->read());
    }

    public function test_a_key_of_another_type_is_not_a_hash(): void
    {
        Redis::connection('mailcow')->client()->set('ACME_TLSA', self::RSA);

        $this->assertSame([], $this->read());
    }

    public function test_an_unavailable_store_gives_no_records(): void
    {
        $this->store('rsa', self::RSA);
        UnavailableSharedStore::bind($this->app);

        $this->assertSame([], $this->read());
    }
}
