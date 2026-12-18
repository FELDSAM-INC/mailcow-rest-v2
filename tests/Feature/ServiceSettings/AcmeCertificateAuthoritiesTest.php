<?php

namespace Tests\Feature\ServiceSettings;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\ServiceSettings\ServiceSettingsFixtures;
use Tests\TestCase;

/**
 * Feature 015: `GET /acme-certificate-authorities`, the certificate authorities of the ACME page,
 * read from the files of mailcow's `AcmeProviders` directory under the read-only mount of
 * `data/web/inc`. The files are input from outside this API: each is checked as upstream's
 * AcmeProviders::parse() checks it, a bad or oversized file is left out, and nothing in the
 * directory can fail the request.
 */
class AcmeCertificateAuthoritiesTest extends TestCase
{
    use ServiceSettingsFixtures;

    private const URI = '/api/v2/acme-certificate-authorities';

    private const LETS_ENCRYPT = [
        'id' => 'letsencrypt', 'name' => "Let's Encrypt", 'directoryUrl' => 'https://acme-v02.api.letsencrypt.org/directory',
        'externalAccountBinding' => 'none', 'test' => false, 'websiteUrl' => 'https://letsencrypt.org', 'isDefault' => true,
    ];

    private ?string $dir = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireServiceSettings();
        $this->asAdmin();
    }

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            File::deleteDirectory($this->dir);
        }

        parent::tearDown();
    }

    /**
     * A mounted `data/web/inc` with the given provider files (name => content).
     *
     * @param  array<string, string|array<string, mixed>>  $files
     */
    private function providers(array $files): string
    {
        $this->dir = storage_path('framework/testing/mailcow-inc-'.Str::random(8));
        $providers = $this->dir.'/lib/mailcow/ServiceSettings/AcmeProviders';
        File::makeDirectory($providers, 0755, true);

        foreach ($files as $name => $content) {
            File::put($providers.'/'.$name, is_string($content) ? $content : (string) json_encode($content, JSON_UNESCAPED_SLASHES));
        }

        config(['restv2.mailcow_inc_dir' => $this->dir]);

        return $providers;
    }

    public function test_the_authority_mailcow_ships_is_listed(): void
    {
        $this->getJson(self::URI)->assertOk()->assertExactJson(['data' => [self::LETS_ENCRYPT], 'meta' => ['total' => 1, 'limit' => 25, 'offset' => 0]]);
        $this->assertSame([], $this->dockerApi()->processManagerCalls());
    }

    public function test_without_the_mount_the_shipped_authority_is_listed(): void
    {
        foreach (['', '/nonexistent/mailcow/web/inc'] as $dir) {
            config(['restv2.mailcow_inc_dir' => $dir]);

            $this->getJson(self::URI)->assertOk()->assertExactJson(['data' => [self::LETS_ENCRYPT], 'meta' => ['total' => 1, 'limit' => 25, 'offset' => 0]]);
        }
    }

    public function test_every_valid_file_is_an_authority(): void
    {
        $this->providers([
            'letsencrypt.json' => (string) file_get_contents(base_path('tests/fixtures/mailcow-inc/lib/mailcow/ServiceSettings/AcmeProviders/letsencrypt.json')),
            'zerossl.json' => ['name' => ' ZeroSSL ', 'directory' => 'https://acme.zerossl.com/v2/DV90', 'eab' => 'required', 'website' => 'https://zerossl.com/documentation/acme/'],
            'buypass-test.json' => ['name' => 'buypass (test)', 'directory' => 'https://api.test4.buypass.no/acme/directory', 'eab' => 'optional', 'test' => true],
            'README.md' => '# not a provider',
        ]);

        $this->getJson(self::URI)->assertOk()->assertExactJson(['data' => [
            ['id' => 'buypass-test', 'name' => 'buypass (test)', 'directoryUrl' => 'https://api.test4.buypass.no/acme/directory', 'externalAccountBinding' => 'optional', 'test' => true, 'websiteUrl' => null, 'isDefault' => false],
            self::LETS_ENCRYPT,
            ['id' => 'zerossl', 'name' => 'ZeroSSL', 'directoryUrl' => 'https://acme.zerossl.com/v2/DV90', 'externalAccountBinding' => 'required', 'test' => false, 'websiteUrl' => 'https://zerossl.com/documentation/acme/', 'isDefault' => false],
        ], 'meta' => ['total' => 3, 'limit' => 25, 'offset' => 0]]);

        $this->getJson(self::URI.'?sort=id&order=desc')->assertOk()->assertJsonPath('data.*.id', ['zerossl', 'letsencrypt', 'buypass-test']);
        $this->getJson(self::URI.'?q=ZERO')->assertOk()->assertJsonPath('data.*.id', ['zerossl']);
        $this->getJson(self::URI.'?q=pass-te')->assertOk()->assertJsonPath('data.*.id', ['buypass-test']);
        $this->getJson(self::URI.'?limit=1&offset=1')->assertOk()->assertJsonPath('data.*.id', ['letsencrypt'])->assertJsonPath('meta.total', 3);
    }

    public function test_a_file_mailcow_itself_would_leave_out_is_left_out(): void
    {
        $valid = ['name' => 'Example CA', 'directory' => 'https://acme.example.org/directory', 'eab' => 'none'];
        $providers = $this->providers([
            'good.json' => $valid,
            'custom.json' => $valid,
            'Upper.json' => $valid,
            'under_score.json' => $valid,
            str_repeat('a', 65).'.json' => $valid,
            'not-json.json' => '{"name": "Example"',
            'a-list.json' => '["Example CA"]',
            'a-string.json' => '"Example CA"',
            'no-name.json' => array_diff_key($valid, ['name' => 1]),
            'empty-name.json' => ['name' => '   '] + $valid,
            'long-name.json' => ['name' => str_repeat('n', 65)] + $valid,
            'name-not-text.json' => ['name' => ['Example']] + $valid,
            'http.json' => ['directory' => 'http://acme.example.org/directory'] + $valid,
            'no-url.json' => ['directory' => 'acme.example.org'] + $valid,
            'script-url.json' => ['directory' => 'https://acme.example.org/"><script>'] + $valid,
            'javascript.json' => ['directory' => 'javascript:alert(1)'] + $valid,
            'bad-eab.json' => ['eab' => 'always'] + $valid,
            'test-not-bool.json' => $valid + ['test' => 'yes'],
            'bad-website.json' => $valid + ['website' => 'http://example.org'],
            'extra-member.json' => $valid + ['command' => 'id'],
            'too-large.json' => $valid + ['website' => 'https://example.org/'.str_repeat('a', 20000)],
            'deep.json' => str_repeat('[', 600).str_repeat(']', 600),
            'binary.json' => random_bytes(64),
            'empty.json' => '',
        ]);
        File::makeDirectory($providers.'/directory.json');
        symlink('/etc/passwd', $providers.'/link.json');

        $this->getJson(self::URI)->assertOk()->assertExactJson(['data' => [
            ['id' => 'good', 'name' => 'Example CA', 'directoryUrl' => 'https://acme.example.org/directory', 'externalAccountBinding' => 'none', 'test' => false, 'websiteUrl' => null, 'isDefault' => false],
        ], 'meta' => ['total' => 1, 'limit' => 25, 'offset' => 0]]);
    }

    public function test_a_mounted_directory_without_a_valid_file_is_an_empty_list(): void
    {
        $this->providers(['broken.json' => '{']);

        $this->getJson(self::URI)->assertOk()->assertExactJson(['data' => [], 'meta' => ['total' => 0, 'limit' => 25, 'offset' => 0]]);
    }

    public function test_more_files_than_the_limit_are_not_read(): void
    {
        $files = [];

        foreach (range(1, 120) as $i) {
            $files[sprintf('ca-%03d.json', $i)] = ['name' => sprintf('CA %03d', $i), 'directory' => "https://acme{$i}.example.org/directory", 'eab' => 'none'];
        }

        $this->providers($files);

        $this->getJson(self::URI.'?limit=1000')->assertOk()->assertJsonPath('meta.total', 100)->assertJsonPath('data.0.id', 'ca-001')->assertJsonPath('data.99.id', 'ca-100');
    }

    public function test_the_list_refuses_invalid_parameters(): void
    {
        $this->withoutRequestValidation();

        $this->getJson(self::URI.'?sort=directoryUrl')->assertStatus(422)->assertJsonPath('errors.sort.0.code', 'notInList');
    }
}
