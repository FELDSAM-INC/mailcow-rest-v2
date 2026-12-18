<?php

namespace App\Services\DnsDiagnostics;

/**
 * One record check of a run (contract `DnsCheck`, feature 010 FR-044): its stable identifier, scope,
 * record name and type, status, optional flag, the expected value in comparison form (or null),
 * every value found, guidance, a reason and notes. Feature 015 (mailcow 2026-12): its group, its
 * state, which follows from the status and the optional flag, and for a TLSA check the key its
 * record belongs to.
 */
final readonly class DnsCheckResult
{
    public const MATCH = 'match';

    public const MISMATCH = 'mismatch';

    public const MISSING = 'missing';

    public const LOOKUP_FAILED = 'lookupFailed';

    public const INFORMATIONAL = 'informational';

    public const EXPECTED_UNKNOWN = 'expectedUnknown';

    public const STATUSES = [self::MATCH, self::MISMATCH, self::MISSING, self::LOOKUP_FAILED, self::INFORMATIONAL, self::EXPECTED_UNKNOWN];

    /**
     * @param  list<string>  $found
     * @param  list<DnsCheckMessage>  $guidance
     * @param  list<DnsCheckMessage>  $notes
     */
    public function __construct(
        public string $id,
        public string $scope,
        public string $recordName,
        public string $recordType,
        public string $status,
        public bool $optional,
        public ?string $expected,
        public array $found,
        public array $guidance,
        public ?DnsCheckMessage $reason,
        public array $notes,
        public ?DnsCheckTlsa $tlsa = null,
    ) {}

    public function group(): string
    {
        return DnsCheckGroup::of($this->recordType, $this->recordName);
    }

    public function state(): string
    {
        return DnsCheckState::of($this->status, $this->optional);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'scope' => $this->scope,
            'group' => $this->group(),
            'recordName' => $this->recordName,
            'recordType' => $this->recordType,
            'status' => $this->status,
            'state' => $this->state(),
            'optional' => $this->optional,
            'expected' => $this->expected,
            'found' => $this->found,
            'guidance' => array_map(fn (DnsCheckMessage $m): array => $m->toArray(), $this->guidance),
            'reason' => $this->reason?->toArray(),
            'notes' => array_map(fn (DnsCheckMessage $m): array => $m->toArray(), $this->notes),
            'tlsa' => $this->tlsa?->toArray(),
        ];
    }
}
