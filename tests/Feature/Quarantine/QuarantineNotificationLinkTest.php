<?php

namespace Tests\Feature\Quarantine;

use App\Auth\Role;
use App\Services\Quarantine\QuarantineItemLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Quarantine\QuarantineTestHelpers;
use Tests\TestCase;

/**
 * The public operations behind the links of a quarantine notification email (legacy
 * `qhandler.php`): `POST /quarantine-links/preview` and `POST /quarantine-links/confirmation`.
 *
 * Opening a link must never change an item: both operations are POST with the secret in the JSON
 * body and the session's anti-forgery token, the preview is read-only, and only a confirmation
 * releases or deletes, once, while the recipient is a mailbox with the quarantine permission.
 */
class QuarantineNotificationLinkTest extends TestCase
{
    use QuarantineTestHelpers;

    private const PREVIEW = '/api/v2/quarantine-links/preview';

    private const CONFIRMATION = '/api/v2/quarantine-links/confirmation';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSpamFilter();
        $this->quarantineMailbox('alice@example.org');
    }

    /**
     * An item of alice's and the request body of its link.
     *
     * @param  array<string, mixed>  $overrides
     * @return array{0: int, 1: array{action: string, token: string}}
     */
    private function link(string $action, string $fixture = 'plain', array $overrides = []): array
    {
        $id = $this->item('alice@example.org', $fixture, $overrides);

        return [$id, ['action' => $action, 'token' => (string) DB::table('quarantine')->where('id', $id)->value('qhash')]];
    }

    /**
     * A signed-out browser's request: the anti-forgery token of its anonymous session.
     *
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function guest(string $uri, array $body): TestResponse
    {
        return $this->postJson($uri, $body, ['X-CSRF-Token' => $this->csrfToken()]);
    }

    public function test_a_signed_out_preview_shows_the_headers_and_the_verdict_and_changes_nothing(): void
    {
        [$id, $body] = $this->link('release', 'cc-bcc', [
            'subject' => 'Meeting',
            'score' => 12.5,
            'action' => 'add header',
            'symbols' => [['name' => 'BAYES_SPAM', 'score' => 5.1, 'options' => ['100%']]],
            'fuzzyHashes' => ['a1b2c3'],
            'sender' => 'bounce@example.net',
        ]);
        $before = (array) $this->itemRow($id);

        $preview = $this->guest(self::PREVIEW, $body)
            ->assertOk()
            ->assertJsonPath('data.subject', 'Meeting')
            ->assertJsonPath('data.headerFrom', 'Sender <sender@example.net>')
            ->assertJsonPath('data.sender', 'bounce@example.net')
            ->assertJsonPath('data.score', 12.5)
            ->assertJsonPath('data.action', 'junk')
            ->assertJsonPath('data.filterAction', 'add header')
            ->assertJsonPath('data.symbols', [['name' => 'BAYES_SPAM', 'score' => 5.1, 'options' => ['100%']]])
            ->assertJsonPath('data.fuzzyHashes', ['a1b2c3'])
            ->assertJsonPath('data.recipients', [
                ['address' => 'alice@example.org', 'source' => 'to'],
                ['address' => 'bob@example.org', 'source' => 'to'],
                ['address' => 'carol@example.org', 'source' => 'cc'],
                ['address' => 'dave@example.net', 'source' => 'bcc'],
                ['address' => 'alice@example.org', 'source' => 'envelope'],
            ]);

        $this->assertStringContainsString('no-store', (string) $preview->headers->get('Cache-Control'));
        $this->assertEqualsCanonicalizing(
            ['subject', 'headerFrom', 'sender', 'recipients', 'score', 'action', 'filterAction', 'symbols', 'fuzzyHashes'],
            array_keys((array) $preview->json('data')),
        );
        $content = (string) $preview->getContent();
        $this->assertStringNotContainsString($body['token'], $content);
        $this->assertStringNotContainsString('See you at ten', $content);

        // The same link previewed for the other action, and again: still nothing happened.
        $this->guest(self::PREVIEW, ['action' => 'delete'] + $body)->assertOk();
        $this->assertSame($before, (array) $this->itemRow($id));
        $this->mailer->assertNothingDelivered();
        $this->spamFilter->assertNoCalls();
        $this->assertSame([], $this->auditOfTarget('quarantineItem', (string) $id));
    }

    public function test_a_confirmed_release_delivers_once_without_learning_and_is_audited_without_an_actor(): void
    {
        [$id, $body] = $this->link('release');

        $this->guest(self::CONFIRMATION, $body)->assertNoContent();

        $this->assertNull($this->itemRow($id));
        $this->mailer->assertDelivered(1);
        $this->assertSame('alice@example.org', $this->mailer->lastDelivery()['recipient']);
        $this->spamFilter->assertNoCalls();

        $audit = $this->auditOfTarget('quarantineItem', (string) $id);
        $this->assertCount(1, $audit);
        $this->assertSame('quarantineItemRelease', $audit[0]->event_type);
        $this->assertSame('success', $audit[0]->outcome);
        $this->assertNull($audit[0]->actor_username);
        $this->assertTrue($audit[0]->details['notificationLink']);
        $this->assertSame('releaseWithoutLearning', $audit[0]->details['action']);
        $this->assertStringNotContainsString($body['token'], (string) json_encode($audit[0]));

        // A link works once.
        $this->guest(self::CONFIRMATION, $body)->assertNotFound();
        $this->guest(self::PREVIEW, $body)->assertNotFound();
        $this->mailer->assertDelivered(1);
    }

    public function test_a_confirmed_release_in_the_attachment_format_needs_no_signed_in_language(): void
    {
        $this->sharedValue('Q_RELEASE_FORMAT', 'attachment');
        [$id, $body] = $this->link('release');

        $this->guest(self::CONFIRMATION, $body)->assertNoContent();

        $this->assertNull($this->itemRow($id));
        $this->mailer->assertDelivered(1);
        $this->assertStringContainsString('.eml', $this->mailer->lastDelivery()['message']);
    }

    public function test_a_confirmed_deletion_removes_the_item_without_delivering_it(): void
    {
        [$id, $body] = $this->link('delete');

        $this->guest(self::CONFIRMATION, $body)->assertNoContent();

        $this->assertNull($this->itemRow($id));
        $this->mailer->assertNothingDelivered();
        $this->spamFilter->assertNoCalls();

        $audit = $this->auditOfTarget('quarantineItem', (string) $id);
        $this->assertCount(1, $audit);
        $this->assertSame('quarantineItemDeletion', $audit[0]->event_type);
        $this->assertNull($audit[0]->actor_username);
        $this->assertTrue($audit[0]->details['notificationLink']);
    }

    public function test_a_signed_in_session_of_another_account_confirms_with_the_link_alone(): void
    {
        [$id, $body] = $this->link('delete');
        $this->asQuarantineUser('bob@example.org');

        $this->postJson(self::CONFIRMATION, $body, ['X-CSRF-Token' => $this->csrfToken()])->assertNoContent();

        $this->assertNull($this->itemRow($id));
        $audit = $this->auditOfTarget('quarantineItem', (string) $id);
        $this->assertNull($audit[0]->actor_username);
        $this->assertTrue($audit[0]->details['notificationLink']);
    }

    public function test_every_browser_session_uses_a_link_and_every_api_key_is_refused(): void
    {
        $f = $this->mailcow();
        $f->admin('link-admin', 'Passw0rd!', 'SSHA256');
        $f->admin('link-restricted', 'Passw0rd!', 'SSHA256', attributes: ['force_pw_update' => '1']);
        $f->domainAdmin('link-reseller', ['example.org'], ['quarantine' => 0, 'spam_policy' => 0, 'ratelimit' => 0], scheme: 'SSHA256');
        $this->quarantineMailbox('bob@example.org', []);

        $sessions = [
            'administrator' => ['link-admin', Role::Admin],
            'restricted administrator' => ['link-restricted', Role::Admin],
            'domain administrator without flags' => ['link-reseller', Role::DomainAdmin],
            'mailbox user without flags' => ['bob@example.org', Role::MailboxUser],
        ];

        foreach ($sessions as $caller => [$username, $role]) {
            [$id, $body] = $this->link('delete');
            $this->forgetCookies();
            $this->signInAs($username, $role);
            $csrf = ['X-CSRF-Token' => $this->csrfToken()];

            $this->postJson(self::PREVIEW, $body, $csrf)->assertOk();
            $this->assertNotNull($this->itemRow($id), $caller);
            $this->postJson(self::CONFIRMATION, $body, $csrf)->assertNoContent();
            $this->assertNull($this->itemRow($id), $caller);
            // The link is the credential: the signed-in account is not the actor.
            $this->assertNull($this->auditOfTarget('quarantineItem', (string) $id)[0]->actor_username, $caller);
        }

        $this->forgetCookies();
        [$id, $body] = $this->link('delete');

        foreach (['readWrite', 'readOnly'] as $accessLevel) {
            $key = $this->keyHeader($this->apiKey('link-admin', $accessLevel));

            foreach ([self::PREVIEW, self::CONFIRMATION] as $uri) {
                $refused = $this->postJson($uri, $body, $key)->assertForbidden();
                $this->assertContains($refused->json('type'), ['/api/v2/problems/session-required', '/api/v2/problems/insufficient-key-scope'], $accessLevel);
            }
        }

        $this->assertNotNull($this->itemRow($id));
    }

    public function test_reading_methods_never_reach_the_operations(): void
    {
        [$id, $body] = $this->link('release');
        $before = (array) $this->itemRow($id);

        foreach ([self::PREVIEW, self::CONFIRMATION] as $uri) {
            foreach (['GET', 'HEAD'] as $method) {
                $this->call($method, $uri.'?action=release&token='.$body['token'])->assertStatus(405);
            }
        }

        $this->assertSame($before, (array) $this->itemRow($id));
        $this->mailer->assertNothingDelivered();
    }

    public function test_the_anti_forgery_token_is_required_and_cross_site_requests_and_api_keys_are_refused(): void
    {
        [$id, $body] = $this->link('delete');
        $this->mailcow()->admin('link-admin', 'Passw0rd!', 'SSHA256');

        foreach ([self::PREVIEW, self::CONFIRMATION] as $uri) {
            $this->postJson($uri, $body)
                ->assertForbidden()
                ->assertJsonPath('type', '/api/v2/problems/csrf-token-mismatch');
            $this->postJson($uri, $body, ['X-CSRF-Token' => $this->csrfToken(), 'Sec-Fetch-Site' => 'cross-site'])
                ->assertForbidden()
                ->assertJsonPath('type', '/api/v2/problems/csrf-token-mismatch');
            $this->postJson($uri, $body, $this->keyHeader($this->apiKey('link-admin')))
                ->assertForbidden()
                ->assertJsonPath('type', '/api/v2/problems/session-required');
        }

        $this->assertNotNull($this->itemRow($id));
    }

    public function test_invalid_requests_are_refused_and_the_secret_is_read_from_the_json_body_only(): void
    {
        $this->withoutRequestValidation();
        [$id, $body] = $this->link('delete');
        $token = $body['token'];
        $csrf = ['X-CSRF-Token' => $this->csrfToken()];

        foreach ([self::PREVIEW, self::CONFIRMATION] as $uri) {
            // In the address instead of the body.
            $this->postJson($uri.'?token='.$token, ['action' => 'delete'], $csrf)
                ->assertUnprocessable()
                ->assertJsonPath('errors.token.0.code', 'required');
            // Malformed secrets, an unknown action and a missing action.
            foreach ([strtoupper($token), substr($token, 1), $token.'0', ' '.$token, [$token], 123] as $malformed) {
                $response = $this->postJson($uri, ['action' => 'delete', 'token' => $malformed], $csrf)->assertUnprocessable();
                $this->assertStringNotContainsString($token, (string) $response->getContent());
            }
            $this->postJson($uri, ['action' => 'learn', 'token' => $token], $csrf)
                ->assertUnprocessable()
                ->assertJsonPath('errors.action.0.code', 'notInList');
            $this->postJson($uri, ['token' => $token], $csrf)
                ->assertUnprocessable()
                ->assertJsonPath('errors.action.0.code', 'required');
            // A form post, as legacy's page sent it, and a body that is not JSON.
            $this->call('POST', $uri, ['action' => 'delete', 'token' => $token], [], [], $this->transformHeadersToServerVars(['Accept' => 'application/json'] + $csrf))
                ->assertUnprocessable();
            $this->call('POST', $uri, [], [], [], $this->transformHeadersToServerVars(['Content-Type' => 'text/plain', 'Accept' => 'application/json'] + $csrf), (string) json_encode($body))
                ->assertStatus(415);
            $this->call('POST', $uri, [], [], [], $this->transformHeadersToServerVars(['Content-Type' => 'application/json', 'Accept' => 'application/json'] + $csrf), '{"action":')
                ->assertStatus(400);
        }

        $this->assertNotNull($this->itemRow($id));
        $this->mailer->assertNothingDelivered();
    }

    public function test_the_link_stops_working_without_the_quarantine_permission_or_the_mailbox(): void
    {
        [$id, $body] = $this->link('release');
        $this->guest(self::PREVIEW, $body)->assertOk();

        DB::table('user_acl')->where('username', 'alice@example.org')->update(['quarantine' => 0]);
        $this->guest(self::PREVIEW, $body)->assertNotFound();
        $this->guest(self::CONFIRMATION, $body)->assertNotFound();

        DB::table('user_acl')->where('username', 'alice@example.org')->update(['quarantine' => 1]);
        $this->guest(self::PREVIEW, $body)->assertOk();

        DB::table('mailbox')->where('username', 'alice@example.org')->delete();
        $this->guest(self::PREVIEW, $body)->assertNotFound();
        $this->guest(self::CONFIRMATION, $body)->assertNotFound();

        $this->assertNotNull($this->itemRow($id));
        $this->mailer->assertNothingDelivered();
        $this->assertSame([], $this->auditOfTarget('quarantineItem', (string) $id));
    }

    public function test_an_unknown_link_is_not_found(): void
    {
        [$id] = $this->link('release');
        $unknown = ['action' => 'release', 'token' => hash('sha256', 'unknown')];

        $this->guest(self::PREVIEW, $unknown)->assertNotFound()->assertJsonPath('type', 'about:blank');
        $this->guest(self::CONFIRMATION, $unknown)->assertNotFound()->assertJsonPath('type', 'about:blank');

        $this->assertNotNull($this->itemRow($id));
    }

    public function test_a_refused_or_failed_delivery_keeps_the_item_and_hides_the_mail_servers_answer(): void
    {
        [$id, $body] = $this->link('release');

        $this->mailer->refuse(550, '550 5.1.1 <alice@example.org>: Recipient address rejected: User unknown in virtual mailbox table');
        $refused = $this->guest(self::CONFIRMATION, $body)
            ->assertStatus(409)
            ->assertJsonPath('type', '/api/v2/problems/quarantine-delivery-refused')
            ->assertJsonMissingPath('smtpCode')
            ->assertJsonMissingPath('smtpResponse');
        $this->assertStringNotContainsString('virtual mailbox table', (string) $refused->getContent());

        $this->mailer->accept()->temporaryFailure('Connection to "postfix:590" timed out.');
        $failed = $this->guest(self::CONFIRMATION, $body)
            ->assertStatus(503)
            ->assertHeader('Retry-After', '30')
            ->assertJsonPath('type', '/api/v2/problems/temporary-failure')
            ->assertJsonMissingPath('dependency')
            ->assertJsonMissingPath('step');
        $this->assertStringNotContainsString('postfix', (string) $failed->getContent());

        $this->assertNotNull($this->itemRow($id));
        $this->mailer->assertNothingDelivered();
        $this->assertSame([], $this->auditOfTarget('quarantineItem', (string) $id));

        // The link still works once the mail server accepts the message.
        $this->mailer->accept();
        $this->guest(self::CONFIRMATION, $body)->assertNoContent();
        $this->assertNull($this->itemRow($id));
    }

    public function test_an_item_another_request_is_processing_is_busy(): void
    {
        [$id, $body] = $this->link('delete');
        $lock = $this->app->make(QuarantineItemLock::class)->acquire($id);
        $this->assertNotNull($lock);

        $this->guest(self::CONFIRMATION, $body)
            ->assertStatus(409)
            ->assertHeader('Retry-After', '5')
            ->assertJsonPath('type', '/api/v2/problems/quarantine-item-busy');
        $this->assertNotNull($this->itemRow($id));

        QuarantineItemLock::release($lock);
        $this->guest(self::CONFIRMATION, $body)->assertNoContent();
        $this->assertNull($this->itemRow($id));
    }

    public function test_previews_and_confirmations_share_a_limit_per_client_address(): void
    {
        config(['restv2.quarantine.link_max_attempts' => 3]);
        [$id, $body] = $this->link('delete');
        $unknown = ['action' => 'delete', 'token' => hash('sha256', 'guess')];
        $csrf = ['X-CSRF-Token' => $this->csrfToken()];

        $this->postJson(self::PREVIEW, $unknown, $csrf)->assertNotFound();
        $this->postJson(self::CONFIRMATION, $unknown, $csrf)->assertNotFound();
        $this->postJson(self::PREVIEW, $body, $csrf)->assertOk();

        foreach ([self::PREVIEW, self::CONFIRMATION] as $uri) {
            $throttled = $this->postJson($uri, $body, $csrf)
                ->assertStatus(429)
                ->assertJsonPath('type', '/api/v2/problems/too-many-requests');
            $this->assertSame((string) $throttled->json('retryAfter'), $throttled->headers->get('Retry-After'));
            $this->assertGreaterThanOrEqual(1, $throttled->json('retryAfter'));
        }

        $this->assertNotNull($this->itemRow($id));

        // Another client address has its own limit.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->postJson(self::CONFIRMATION, $body, $csrf)
            ->assertNoContent();
        $this->assertNull($this->itemRow($id));
    }
}
