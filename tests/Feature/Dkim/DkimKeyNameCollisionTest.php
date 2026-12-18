<?php

namespace Tests\Feature\Dkim;

use App\Auth\AccountKind;
use App\Auth\AuthMethod;
use App\Auth\Principal;
use App\Auth\Role;
use App\Services\Audit\AuditContext;
use App\Services\Dkim\DkimKeyService;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Dkim\DkimFixtures;
use Tests\Support\Dkim\DkimTestHelpers;
use Tests\TestCase;

/**
 * mailcow stores a private key under `<selector>.<name>` in DKIM_PRIV_KEYS, and a selector may
 * hold dots. The selector `dkim.sub` of `example.org` and the selector `dkim` of `sub.example.org`
 * therefore name the same field: before this check, a key written for one of them replaced the
 * private key of the other, also across domain administrators (fixed upstream in mailcow 2026-12,
 * `dkim_key_name_taken()`).
 */
class DkimKeyNameCollisionTest extends TestCase
{
    use DkimTestHelpers;

    private string $victimPrivateKey = '';

    protected function setUp(): void
    {
        parent::setUp();

        $f = $this->mailcow();
        $f->domain('example.org');
        $f->domain('sub.example.org');
        $f->domain('other.example');
        $f->dkimKey('sub.example.org', 'dkim', 1024);
        $f->dkimKey('other.example', 'dkim.sub', 1024);
        $this->victimPrivateKey = (string) $this->dkimField('DKIM_PRIV_KEYS', 'dkim.sub.example.org');
        $this->assertNotSame('', $this->victimPrivateKey);
    }

    private function assertVictimUntouched(): void
    {
        $this->assertSame($this->victimPrivateKey, $this->dkimField('DKIM_PRIV_KEYS', 'dkim.sub.example.org'));
        $this->assertSame('dkim', $this->dkimField('DKIM_SELECTORS', 'sub.example.org'));
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertRefused(TestResponse $response): void
    {
        $response->assertStatus(409)->assertJsonPath('type', 'about:blank');
        $this->assertStringContainsString('dkim.sub.example.org', (string) $response->json('detail'));
        $this->assertStringNotContainsString('PRIVATE KEY', (string) $response->getContent());
        $this->assertVictimUntouched();
    }

    public function test_generation_does_not_take_the_key_name_of_another_domain(): void
    {
        $this->asAdmin();

        $this->assertRefused($this->send('POST', '/api/v2/dkim-keys', ['name' => 'example.org', 'selector' => 'dkim.sub', 'keySize' => 1024]));

        $this->assertNull($this->dkimField('DKIM_SELECTORS', 'example.org'));
        $this->assertNull($this->dkimField('DKIM_PUB_KEYS', 'example.org'));
    }

    public function test_a_domain_administrator_cannot_reach_the_key_of_a_domain_outside_the_scope(): void
    {
        $this->asDomainAdmin(['example.org']);

        $this->assertRefused($this->send('POST', '/api/v2/dkim-keys', ['name' => 'example.org', 'selector' => 'dkim.sub', 'keySize' => 1024]));
        $this->assertNull($this->dkimField('DKIM_SELECTORS', 'example.org'));
    }

    public function test_a_rotation_to_the_colliding_selector_keeps_both_keys(): void
    {
        $this->asAdmin();
        $this->send('POST', '/api/v2/dkim-keys', ['name' => 'example.org', 'keySize' => 1024])->assertCreated();
        $own = (string) $this->dkimField('DKIM_PRIV_KEYS', 'dkim.example.org');

        $this->assertRefused($this->send('POST', '/api/v2/dkim-keys', ['name' => 'example.org', 'selector' => 'dkim.sub', 'keySize' => 1024, 'overwrite' => true]));

        $this->assertSame('dkim', $this->dkimField('DKIM_SELECTORS', 'example.org'));
        $this->assertSame($own, $this->dkimField('DKIM_PRIV_KEYS', 'dkim.example.org'));
    }

    public function test_a_rotation_that_keeps_its_own_selector_still_works(): void
    {
        $this->asAdmin();

        $this->send('POST', '/api/v2/dkim-keys', ['name' => 'sub.example.org', 'keySize' => 1024, 'overwrite' => true])->assertOk();

        $this->assertNotSame($this->victimPrivateKey, $this->dkimField('DKIM_PRIV_KEYS', 'dkim.sub.example.org'));
        $this->assertSame('dkim', $this->dkimField('DKIM_SELECTORS', 'sub.example.org'));
    }

    public function test_an_import_does_not_take_the_key_name_of_another_domain(): void
    {
        $this->asAdmin();

        $this->assertRefused($this->send('POST', '/api/v2/dkim-keys/example.org/import', ['privateKey' => DkimFixtures::RSA_1024_PRIVATE, 'selector' => 'dkim.sub']));
        $this->assertNull($this->dkimField('DKIM_SELECTORS', 'example.org'));
    }

    public function test_a_copy_does_not_take_the_key_name_of_another_domain(): void
    {
        $this->asAdmin();

        // The source's selector `dkim.sub` would give the target the key name dkim.sub.example.org.
        $this->assertRefused($this->send('POST', '/api/v2/dkim-keys/other.example/copy', ['target' => 'example.org']));
        $this->assertNull($this->dkimField('DKIM_SELECTORS', 'example.org'));
    }

    public function test_the_key_of_a_new_domain_does_not_take_the_key_name_of_another_domain(): void
    {
        $context = new AuditContext(new Principal('admin', Role::Admin, AccountKind::Admin, AuthMethod::Password), 'domainCreation');

        $step = $this->app->make(DkimKeyService::class)->generateForNewName('example.org', 'dkim.sub', 1024, $context);

        $this->assertSame('failed', $step->outcome);
        $this->assertNull($this->dkimField('DKIM_SELECTORS', 'example.org'));
        $this->assertVictimUntouched();
    }
}
