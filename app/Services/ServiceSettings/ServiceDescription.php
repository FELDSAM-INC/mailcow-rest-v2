<?php

namespace App\Services\ServiceSettings;

/**
 * What a container says about itself (feature 015): mailcow-pm publishes it from the manifest of
 * its image in the Redis hash `PM_SERVICES`. The interface may set exactly these settings, so no
 * list of them exists in this code. A port of upstream's `Mailcow\ServiceSettings\Description`.
 *
 * The description is input from another container: it is parsed strictly and bounded in size, and
 * a description of another form does not exist for this API. An instance is only ever made from
 * what was published, never from a request, which is why the process manager takes one instead
 * of a name (ProcessManager).
 */
final readonly class ServiceDescription
{
    /** mailcow-pm bounds the published information at 1 MiB; the rest of a description is small. */
    public const MAX_BYTES = 2097152;

    public const SERVICE = '/^[a-z0-9][a-z0-9-]{0,31}$/D';

    /** The same form as a route parameter (contract `ServiceName`). */
    public const ROUTE_PATTERN = '[a-z0-9][a-z0-9-]{0,31}';

    public const SETTING = '/^[A-Z][A-Z0-9_]*$/D';

    /**
     * @param  array<string, array<string, mixed>>  $settings  name => type and what the type needs (for example `values`)
     * @param  list<string>  $secrets  names of the write-only settings
     * @param  array<mixed>  $info  output of the describe command of the image, for example the DNS APIs of acme.sh
     */
    private function __construct(
        public string $service,
        public array $settings,
        public array $secrets,
        public array $info,
        public ?int $published,
    ) {}

    public static function parse(string $json): ?self
    {
        if (strlen($json) > self::MAX_BYTES) {
            return null;
        }

        $data = json_decode($json, true, 64);

        if (! is_array($data) || ! is_string($data['service'] ?? null) || preg_match('/^[a-z0-9][a-z0-9-]*$/D', $data['service']) !== 1
            || $data['service'] === 'global' || ! is_array($data['settings'] ?? null) || ! is_array($data['secrets'] ?? [])) {
            return null;
        }

        // The table holds a service in 32 characters, and this API addresses it in a path.
        if (preg_match(self::SERVICE, $data['service']) !== 1) {
            return null;
        }

        $settings = [];

        foreach ($data['settings'] as $name => $definition) {
            if (preg_match(self::SETTING, (string) $name) !== 1 || ! is_array($definition) || ! is_string($definition['type'] ?? null)) {
                return null;
            }

            $settings[(string) $name] = $definition;
        }

        $secrets = array_values(array_filter($data['secrets'] ?? [], fn (mixed $name): bool => is_string($name) && isset($settings[$name])));

        return new self(
            $data['service'],
            $settings,
            $secrets,
            is_array($data['info'] ?? null) ? $data['info'] : [],
            is_int($data['published'] ?? null) ? $data['published'] : null,
        );
    }

    public function isSecret(string $name): bool
    {
        return in_array($name, $this->secrets, true);
    }

    /**
     * The compose service of the container, as upstream's DockerApiPmClient maps it. The service
     * name was checked when the description was parsed.
     */
    public function containerName(): string
    {
        return $this->service.'-mailcow';
    }
}
