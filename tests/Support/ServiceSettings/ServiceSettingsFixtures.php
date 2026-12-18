<?php

namespace Tests\Support\ServiceSettings;

use App\Clients\DockerApi\DockerCallResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Settings\SettingsTestHelpers;

/**
 * Feature 015: what a mailcow 2026-12 installation offers the service settings.
 *
 *  - publish(): the description the acme container writes to Redis `PM_SERVICES`, built from its
 *    manifest and the DNS API list as mailcow-pm does (Manifest.description() and publish()),
 *    from upstream's own files (tests/fixtures/service-settings, copied by
 *    scripts/legacy/copy-service-settings-fixtures.sh). Compared with the value a mailcow 2026-12a
 *    installation holds (18 December 2026): identical in `service`, `settings`, `secrets` and
 *    `info`, order included; only `published` differs.
 *  - acmeRunning(): a process manager behind the faked dockerapi that behaves like mailcow-pm:
 *    `status` reports the environment overridden by the rows it loaded last, `reload` loads the
 *    rows of `service_settings` again, `run` accepts. Its status answer is the recorded answer of
 *    `mailcow-pm status` of that installation (recorded/pm-status-acme.json: names replaced by
 *    example.org ones, key digests replaced, times shifted by one offset; nothing else changed),
 *    with only the `settings` member computed. A test that needs more than the recorded answer
 *    holds (a second certificate folder, CA certificates) adds entries of the recorded form.
 *
 * Tests of the feature skip on a schema without `service_settings` (requireServiceSettings());
 * ServiceSettingsCapabilityTest covers that schema.
 */
trait ServiceSettingsFixtures
{
    use SettingsTestHelpers;

    public const MARKER_SECRET = 'MooServiceSecret_7x-marker';

    public const MARKER_CREDENTIAL = 'MooCredentialValue-7x.marker';

    /** @var array<string, string> the rows the faked process manager loaded last */
    private array $pmLoaded = [];

    /** @var array<string, string> the environment of the faked acme container (mailcow.conf) */
    private array $pmEnvironment = [];

    protected function serviceSettingsAvailable(): bool
    {
        return Schema::hasTable('service_settings');
    }

    protected function requireServiceSettings(): void
    {
        if (! $this->serviceSettingsAvailable()) {
            $this->markTestSkipped('Requires the 2026-12 schema (table service_settings).');
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected static function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../../fixtures/service-settings/'.$name), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The description of the acme service as mailcow-pm publishes it.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected static function acmeDescription(array $overrides = []): array
    {
        $settings = [];

        foreach (self::fixture('mailcow-pm.json')['settings'] as $name => $definition) {
            $settings[$name] = is_string($definition) ? ['type' => $definition] : $definition;
        }

        return $overrides + [
            'service' => 'acme',
            'settings' => $settings,
            'secrets' => array_keys(array_filter($settings, fn (array $d): bool => in_array($d['type'], ['secret', 'credentials'], true))),
            'info' => self::fixture('dns-apis.json'),
            'published' => 1797596400,
        ];
    }

    /**
     * Writes a description to `PM_SERVICES`; a string is written as it is.
     *
     * @param  array<string, mixed>|string|null  $description
     */
    protected function publish(string $service = 'acme', array|string|null $description = null): void
    {
        $description ??= self::acmeDescription();
        $this->redis()->hSet('PM_SERVICES', $service, is_string($description) ? $description : (string) json_encode($description, JSON_UNESCAPED_SLASHES));
    }

    /**
     * Rows of `service_settings`, as the classic interface writes them.
     *
     * @param  array<string, string>  $values
     */
    protected function store(array $values, string $service = 'acme'): void
    {
        foreach ($values as $name => $value) {
            DB::table('service_settings')->updateOrInsert(['service' => $service, 'name' => $name], ['value' => $value]);
        }
    }

    /**
     * @return array<string, string>
     */
    protected function stored(string $service = 'acme'): array
    {
        return DB::table('service_settings')->where('service', $service)->orderBy('name')->pluck('value', 'name')->map(fn (mixed $v): string => (string) $v)->all();
    }

    /**
     * A running acme container: the published description and a process manager that loaded the
     * rows stored so far.
     *
     * @param  array<string, string>  $environment  mailcow.conf values that differ from the defaults
     */
    protected function acmeRunning(array $environment = []): void
    {
        $this->publish();
        $this->pmEnvironment = $environment;

        // The environment of the recorded installation: 14 of the 16 settings, every value a string.
        foreach (self::recordedStatus()['settings'] as $name => $setting) {
            $this->pmEnvironment += [$name => (string) ($setting['value'] ?? '')];
        }

        $this->pmLoaded = $this->pmRows();

        $this->dockerApi()
            ->withProcessManager('acme-mailcow', 'status', fn (): array => $this->pmStatus())
            ->withProcessManager('acme-mailcow', 'reload', function (): array {
                $rows = $this->pmRows();
                $changed = $rows !== $this->pmLoaded;
                $this->pmLoaded = $rows;

                return ['ok' => true, 'changed' => $changed];
            })
            ->withProcessManager('acme-mailcow', 'run', ['ok' => true]);
    }

    /** The acme container is stopped: dockerapi finds no running container. */
    protected function acmeStopped(): void
    {
        foreach (['status', 'reload', 'run'] as $task) {
            $this->dockerApi()->withProcessManager('acme-mailcow', $task, DockerCallResult::failed('No running container of acme-mailcow in compose project mailcowdockerized.'));
        }
    }

    /**
     * The answer of `mailcow-pm status`: the recorded one with the settings the faked process
     * manager has now (Settings.public() of mailcow-pm: secrets report only whether they are set).
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function pmStatus(array $overrides = []): array
    {
        $secrets = ['ACME_EAB_HMAC_KEY', 'ACME_DNS_CREDENTIALS'];
        $settings = [];

        foreach ($this->pmEnvironment as $name => $value) {
            $settings[$name] = ['value' => $value, 'source' => 'env'];
        }

        foreach ($this->pmLoaded as $key => $value) {
            [$scope, $name] = explode('/', $key, 2);

            if ($scope === 'global' && isset($this->pmLoaded['acme/'.$name])) {
                continue;
            }

            $settings[$name] = ['value' => $value, 'source' => $scope === 'global' ? 'global' : 'service'];
        }

        foreach ($secrets as $name) {
            if (isset($settings[$name])) {
                $settings[$name] = ['value' => null, 'set' => $settings[$name]['value'] !== '', 'source' => $settings[$name]['source']];
            }
        }

        return $overrides + ['settings' => $settings] + self::recordedStatus();
    }

    /**
     * The answer of `mailcow-pm status` in the acme container of a mailcow 2026-12a installation,
     * anonymised (see the class comment).
     *
     * @return array<string, mixed>
     */
    protected static function recordedStatus(): array
    {
        return self::fixture('recorded/pm-status-acme.json');
    }

    /**
     * The output of acme-status.py in the recorded answer: one certificate folder, the server
     * certificate with an RSA key, no published TLSA record, no CA certificate, no DNS access data.
     *
     * @return array<string, mixed>
     */
    protected static function acmeServiceStatus(): array
    {
        return self::recordedStatus()['service_status'];
    }

    /**
     * The rows mailcow-pm reads for acme: `<scope>/<name>` => value.
     *
     * @return array<string, string>
     */
    private function pmRows(): array
    {
        $rows = [];

        foreach (DB::table('service_settings')->whereIn('service', ['acme', 'global'])->orderBy('service')->orderBy('name')->get() as $row) {
            $rows[$row->service.'/'.$row->name] = (string) $row->value;
        }

        return $rows;
    }
}
