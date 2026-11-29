<?php

namespace App\Services\Aliases;

use App\Audit\AuditEventType;
use App\Auth\Principal;
use App\Services\Audit\AuditLogger;
use App\Services\Domains\DomainAccessLock;
use App\Services\Groupware\GroupwareCacheFlush;
use App\Services\Groupware\GroupwareOutcome;
use App\Services\Groupware\GroupwareRefresh;
use App\Services\Mailboxes\AddressAvailability;
use App\Services\Mailboxes\AddressLock;
use App\Support\Http\FieldViolations;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Alias creation, legacy mailbox('add', 'alias') for one address (feature 004 FR-020–FR-028,
 * FR-032–FR-034, research R3–R9):
 *
 *  1. normalise and check every field and entry, collecting all violations (`422`), the external
 *     destinations disabled by the server setting included;
 *  2. the `aliasExternalGoto` permission for external destinations of domain administrators (`403`);
 *  3. under 003's address lock, in one transaction: lock the primary domain row, check that the
 *     address is free (`409 address-in-use`) and that the alias limit has room
 *     (`409 domain-alias-limit-reached`), insert with legacy's column list (a comment that was not
 *     sent is NULL, as legacy's add form, which has no comment fields, stores it), remove the
 *     explicit sender permissions the alias makes redundant, refresh the destinations' groupware
 *     entries in a savepoint, write the audit record;
 *  4. after the commit, flush the groupware cache.
 *
 * Copies over alias domains use it too, as creations by the caller (FR-037).
 */
class AliasCreator
{
    public function __construct(
        private readonly AliasRules $rules,
        private readonly AliasLimit $limit,
        private readonly AliasAddressAvailability $availability,
        private readonly AliasSenderAclEffects $senderAcl,
        private readonly AddressLock $locks,
        private readonly GroupwareRefresh $groupware,
        private readonly GroupwareCacheFlush $flush,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $input  the sent members of `AliasCreateRequest`
     * @return int the identifier of the new alias
     */
    public function create(Principal $principal, array $input, ?string $bulkRequestId = null, ?int $copiedFromAliasId = null): int
    {
        $violations = new FieldViolations;
        $address = $this->rules->address($principal, $input['address'] ?? null, $violations);
        $indexes = [];
        // A creation always has a destination: without one, `destinations` is required.
        $destination = $this->rules->destination($input + ['destinationType' => AliasDestination::ADDRESSES], null, $violations, $indexes);
        $nothingStored = AliasDestination::addresses([]);

        foreach (['publicComment', 'privateComment'] as $field) {
            $this->rules->comment($field, $input[$field] ?? null, $violations);
        }

        if ($address !== null && $destination !== null) {
            $this->rules->checkDestinations($destination, $address->address, $indexes, $nothingStored, $violations);
        }

        $violations->throwIfAny();
        assert($address !== null && $destination !== null);

        $this->rules->authorizeExternal($principal, $destination, $nothingStored, $indexes);

        $values = [
            'address' => $address->address,
            'destinationType' => $destination->type,
            'destinations' => $destination->addresses,
            'active' => (bool) ($input['active'] ?? true),
            'senderAllowed' => (bool) ($input['senderAllowed'] ?? true),
            'groupwareVisible' => (bool) ($input['groupwareVisible'] ?? true),
            'internal' => (bool) ($input['internal'] ?? false),
            'publicComment' => (string) ($input['publicComment'] ?? ''),
            'privateComment' => (string) ($input['privateComment'] ?? ''),
        ];
        // Stored comments: NULL when not sent, like legacy; reads give "" for both forms.
        $comments = [
            'public_comment' => isset($input['publicComment']) ? (string) $input['publicComment'] : null,
            'private_comment' => isset($input['privateComment']) ? (string) $input['privateComment'] : null,
        ];

        [$id, $outcome] = $this->locks->run([$address->address], fn (): array => DB::transaction(
            fn (): array => $this->store($principal, $address, $destination, $values, $comments, $bulkRequestId, $copiedFromAliasId),
            3,
        ));

        if ($outcome === GroupwareOutcome::Done) {
            $this->flush->flush();
        }

        return $id;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array{public_comment: string|null, private_comment: string|null}  $comments
     * @return array{int, GroupwareOutcome}
     */
    private function store(Principal $principal, AliasAddress $address, AliasDestination $destination, array $values, array $comments, ?string $bulkRequestId, ?int $copiedFromAliasId): array
    {
        $target = DB::table('alias_domain')->where('alias_domain', $address->domain)->sharedLock()->value('target_domain');
        $primary = $target ?? $address->domain;
        if ($copiedFromAliasId !== null) {
            $source = AliasUpdater::lockedRow($principal, $copiedFromAliasId);
            if ($target !== $source->domain) {
                throw new NotFoundHttpException('The alias domain does not exist.');
            }
        }

        if ($this->limit->lockPrimaryDomain($primary) === null || ! app(DomainAccessLock::class)->includingAliases($principal, $address->domain)) {
            $violations = new FieldViolations;
            $violations->add('address', 'notFound', ['resource' => 'domain'], 'The domain does not exist.');
            $violations->throwIfAny();
        }
        $this->availability->assertFree($address->address);
        $this->limit->assertRoom($primary, 1);

        try {
            $id = (int) DB::table('alias')->insertGetId([
                'address' => $address->address,
                'public_comment' => $comments['public_comment'],
                'private_comment' => $comments['private_comment'],
                'goto' => $destination->toGoto(),
                'domain' => $address->domain,
                'sogo_visible' => (int) $values['groupwareVisible'],
                'internal' => (int) $values['internal'],
                'sender_allowed' => (int) $values['senderAllowed'],
                'active' => (int) $values['active'],
            ]);
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw AddressAvailability::inUse($address->address, 'alias');
            }

            throw $e;
        }

        $this->senderAcl->afterSave($address->address, $destination, $values['senderAllowed']);
        $outcome = $this->groupware->inSavepoint($destination->mailboxCandidates());

        $details = ['values' => $values, 'groupwareUpdate' => $outcome->value];

        if ($copiedFromAliasId !== null) {
            $details['copiedFromAliasId'] = $copiedFromAliasId;
        }

        if ($bulkRequestId !== null) {
            $details['bulkRequestId'] = $bulkRequestId;
        }

        $this->audit->record(AuditEventType::AliasCreation, true, $principal, ['type' => 'alias', 'id' => (string) $id, 'name' => $address->address], null, null, $details);

        return [$id, $outcome];
    }
}
