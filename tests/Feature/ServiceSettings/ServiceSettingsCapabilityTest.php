<?php

namespace Tests\Feature\ServiceSettings;

use App\Auth\Role;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ServiceSettings\ServiceSettingsFixtures;
use Tests\TestCase;

/**
 * Feature 015 (specs/015-mailcow-2026-12/tasks.md, "Rules for this feature"): service settings are
 * offered when the installation has the table `service_settings`, whatever its schema string says.
 * Without it (mailcow 2026-11) every operation answers the refusal that the operations needing
 * mailcow 2026-11 use on older installations (`409`, `about:blank`), after the role check and
 * before anything is read or sent, and the settings capabilities say so beforehand.
 *
 * Runs on both schema fixtures: each asserts its side.
 */
class ServiceSettingsCapabilityTest extends TestCase
{
    use ServiceSettingsFixtures;

    /**
     * @return array<string, array{string, string, array<string, mixed>|null}>
     */
    public static function operations(): array
    {
        return [
            'listSettingsServices' => ['GET', '/api/v2/settings/services', null],
            'getServiceSettings' => ['GET', '/api/v2/settings/services/acme', null],
            'updateServiceSettings' => ['PATCH', '/api/v2/settings/services/acme', ['values' => ['AUTODISCOVER_SAN' => false]]],
            'getServiceStatus' => ['GET', '/api/v2/settings/services/acme/status', null],
            'runServiceJobs' => ['POST', '/api/v2/settings/services/acme/job-runs', null],
            'listAcmeCertificateAuthorities' => ['GET', '/api/v2/acme-certificate-authorities', null],
        ];
    }

    /**
     * The interface decides from the identity whether to offer "Services", as it does for the
     * features of mailcow 2026-11, so that its navigation needs no request of its own. The flag
     * describes the installation, not the caller: every role gets it.
     */
    #[DataProvider('identityCallers')]
    public function test_the_identity_reports_whether_service_settings_are_offered(string $username, Role $role): void
    {
        $f = $this->mailcow();
        $f->domain('example.org');
        $f->admin('admin', 'Passw0rd!', 'SSHA256');
        $f->domainAdmin('reseller', ['example.org'], scheme: 'SSHA256');
        $f->mailbox('alice@example.org', 'Passw0rd!', 'SSHA256');
        $this->signInAs($username, $role);

        $this->getJson('/api/v2/me')->assertOk()->assertJsonPath('data.features.serviceSettings', $this->serviceSettingsAvailable());
    }

    /**
     * @return array<string, array{string, Role}>
     */
    public static function identityCallers(): array
    {
        return [
            'administrator' => ['admin', Role::Admin],
            'domain administrator' => ['reseller', Role::DomainAdmin],
            'mailbox user' => ['alice@example.org', Role::MailboxUser],
        ];
    }

    public function test_the_settings_capabilities_report_whether_service_settings_are_offered(): void
    {
        $this->asAdmin();

        $this->getJson('/api/v2/capabilities/settings')->assertOk()->assertJsonPath('data.serviceSettings', $this->serviceSettingsAvailable());
    }

    /**
     * @param  array<string, mixed>|null  $body
     */
    #[DataProvider('operations')]
    public function test_an_installation_without_the_table_refuses_every_operation(string $method, string $uri, ?array $body): void
    {
        if ($this->serviceSettingsAvailable()) {
            $this->markTestSkipped('Requires a schema without service_settings (2026-11).');
        }

        // Even a published description and a running container do not make the feature available.
        $this->redis()->hSet('PM_SERVICES', 'acme', (string) json_encode(self::acmeDescription()));
        $this->dockerApi()->withProcessManager('acme-mailcow', 'status', ['ok' => true]);

        foreach ([[], $this->adminKey()] as $key) {
            $key === [] ? $this->asAdmin() : $this->forgetCookies();

            $this->send($method, $uri, $body, $key)
                ->assertStatus(409)
                ->assertJsonPath('type', 'about:blank')
                ->assertJsonPath('detail', 'Service settings require mailcow 2026-12.');
        }

        $this->assertSame([], $this->dockerApi()->processManagerCalls());
    }

    /**
     * @param  array<string, mixed>|null  $body
     */
    #[DataProvider('operations')]
    public function test_the_role_is_checked_before_the_capability(string $method, string $uri, ?array $body): void
    {
        if ($this->serviceSettingsAvailable()) {
            $this->markTestSkipped('Requires a schema without service_settings (2026-11).');
        }

        $this->mailcow()->domain('example.org');
        $this->asDomainAdmin(['example.org']);

        $this->send($method, $uri, $body)->assertForbidden()->assertJsonPath('type', '/api/v2/problems/forbidden');
    }

    public function test_an_invalid_body_does_not_hide_the_refusal(): void
    {
        if ($this->serviceSettingsAvailable()) {
            $this->markTestSkipped('Requires a schema without service_settings (2026-11).');
        }

        $this->asAdmin();
        $this->withoutRequestValidation();

        $this->send('PATCH', '/api/v2/settings/services/acme', ['values' => 'x'])->assertStatus(409);
    }
}
