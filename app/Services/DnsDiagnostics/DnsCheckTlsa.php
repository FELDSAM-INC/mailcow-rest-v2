<?php

namespace App\Services\DnsDiagnostics;

/**
 * Which key a TLSA check belongs to (contract `DnsCheckTlsa`, feature 015, legacy
 * dns_diagnostics.php 97-120 and 493-506): the active record is the one of the key the server
 * presents on SMTP port 25, a standby record the one of another key of mailcow's ACME client, for
 * switching the key type. The key type is the ACME client's name of the key (`rsa`, `ecdsa`), null
 * when the presented key is none of its keys. `daneFails` is set on the active record once the host
 * publishes TLSA records without it.
 */
final readonly class DnsCheckTlsa
{
    public const ACTIVE = 'active';

    public const STANDBY = 'standby';

    public function __construct(
        public string $role,
        public ?string $keyType,
        public bool $daneFails = false,
    ) {}

    public function failingDane(): self
    {
        return new self($this->role, $this->keyType, true);
    }

    /**
     * @return array{role: string, keyType: string|null, daneFails: bool}
     */
    public function toArray(): array
    {
        return ['role' => $this->role, 'keyType' => $this->keyType, 'daneFails' => $this->daneFails];
    }
}
