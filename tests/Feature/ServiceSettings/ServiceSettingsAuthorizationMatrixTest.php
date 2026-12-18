<?php

namespace Tests\Feature\ServiceSettings;

use App\Auth\Role;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ServiceSettings\ServiceSettingsFixtures;
use Tests\TestCase;

/**
 * Feature 015 (constitution VI, quality gate 5): every operation of the service settings for every
 * kind of caller. Administrators only; an administrator's read-only key may read and may neither
 * change settings nor start jobs; a restricted session reaches nothing. Every refusal of a write by
 * an authenticated caller writes exactly one failure audit record, changes nothing and sends
 * nothing to the process manager; anonymous requests and reads write none.
 */
class ServiceSettingsAuthorizationMatrixTest extends TestCase
{
    use ServiceSettingsFixtures;

    private const CALLERS = [
        'anonymous', 'restrictedSession', 'adminSession', 'adminKey', 'adminReadOnlyKey',
        'domainAdminSession', 'domainAdminKey', 'domainAdminReadOnlyKey', 'mailboxSession',
    ];

    /** @var array<string, string> */
    private array $keys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireServiceSettings();

        $f = $this->mailcow();
        $f->domain('example.org');
        $f->admin('admin', 'Passw0rd!', 'SSHA256');
        $f->admin('restricted', 'Passw0rd!', 'SSHA256', attributes: ['force_pw_update' => '1']);
        $f->domainAdmin('reseller', ['example.org'], scheme: 'SSHA256');
        $f->mailbox('alice@example.org', 'Passw0rd!', 'SSHA256');
        $this->keys = [
            'adminKey' => $this->apiKey('admin')['secret'],
            'adminReadOnlyKey' => $this->apiKey('admin', 'readOnly')['secret'],
            'domainAdminKey' => $this->apiKey('reseller')['secret'],
            'domainAdminReadOnlyKey' => $this->apiKey('reseller', 'readOnly')['secret'],
        ];
        $this->acmeRunning();
    }

    /**
     * operation => [method, path, body, audit event of a write or null].
     *
     * @return array<string, array{string, string, array<string, mixed>|null, string|null}>
     */
    private static function requests(): array
    {
        return [
            'listSettingsServices' => ['GET', '/api/v2/settings/services', null, null],
            'getServiceSettings' => ['GET', '/api/v2/settings/services/acme', null, null],
            'updateServiceSettings' => ['PATCH', '/api/v2/settings/services/acme', ['values' => ['AUTODISCOVER_SAN' => false]], 'serviceSettingsUpdate'],
            'getServiceStatus' => ['GET', '/api/v2/settings/services/acme/status', null, null],
            'runServiceJobs' => ['POST', '/api/v2/settings/services/acme/job-runs', null, 'serviceJobRun'],
            'listAcmeCertificateAuthorities' => ['GET', '/api/v2/acme-certificate-authorities', null, null],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        $cases = [];

        foreach (array_keys(self::requests()) as $operation) {
            foreach (self::CALLERS as $caller) {
                $cases["{$operation} as {$caller}"] = [$operation, $caller];
            }
        }

        return $cases;
    }

    /**
     * @return array{int, string|null}
     */
    private static function expected(string $operation, string $caller): array
    {
        $write = self::requests()[$operation][3] !== null;

        return match (true) {
            $caller === 'anonymous' => [401, 'unauthenticated'],
            $caller === 'restrictedSession' => [403, 'pending-action-required'],
            $write && str_ends_with($caller, 'ReadOnlyKey') => [403, 'insufficient-key-scope'],
            str_starts_with($caller, 'admin') => [200, null],
            default => [403, 'forbidden'],
        };
    }

    #[DataProvider('cases')]
    public function test_every_operation_for_every_caller(string $operation, string $caller): void
    {
        [$method, $path, $body, $event] = self::requests()[$operation];
        [$status, $type] = self::expected($operation, $caller);
        $headers = [];

        match ($caller) {
            'anonymous' => null,
            'restrictedSession' => $this->signInAs('restricted', Role::Admin),
            'adminSession' => $this->signInAs('admin', Role::Admin),
            'domainAdminSession' => $this->signInAs('reseller', Role::DomainAdmin),
            'mailboxSession' => $this->signInAs('alice@example.org', Role::MailboxUser),
            default => $headers = ['X-API-Key' => $this->keys[$caller]],
        };

        // An anonymous caller has no session to take an anti-forgery token from.
        $response = match (true) {
            $caller !== 'anonymous' || $method === 'GET' => $this->send($method, $path, $body, $headers),
            $method === 'PATCH' => $this->patchMerge($path, $body ?? []),
            default => $this->postEmpty($path),
        };

        $response->assertStatus($status);

        if ($type !== null) {
            $response->assertJsonPath('type', '/api/v2/problems/'.$type);
        }

        if ($status !== 200) {
            $this->assertSame([], $this->stored(), 'a refused request stored a value');
            $this->assertSame([], $this->dockerApi()->processManagerCalls(), 'a refused request reached the process manager');
            $this->assertStringNotContainsString('AUTODISCOVER_SAN', (string) $response->getContent());
        }

        if ($event !== null) {
            $records = DB::table('restv2_audit_events')->where('event_type', $event)->get();
            $this->assertCount($caller === 'anonymous' ? 0 : 1, $records);
            $this->assertSame($caller === 'anonymous' ? [] : [$status === 200 ? 'success' : 'failure'], $records->pluck('outcome')->all());
        } else {
            $this->assertSame(0, DB::table('restv2_audit_events')->whereIn('event_type', ['serviceSettingsUpdate', 'serviceJobRun'])->count());
        }
    }

    public function test_the_matrix_covers_every_operation_of_this_part_of_the_feature(): void
    {
        /** @var array{features: array<string, array{operations: list<string>}>} $registry */
        $registry = json_decode((string) file_get_contents(base_path('tests/feature-registry.json')), true);

        $this->assertSame([], array_diff(array_keys(self::requests()), $registry['features']['015-mailcow-2026-12']['operations']));
        $this->assertCount(6, self::requests());
        $this->assertCount(9, self::CALLERS);
    }
}
