<?php

namespace App\Services\ServiceSettings;

use App\Clients\SharedStore\SharedStore;
use App\Clients\SharedStore\SharedStoreUnavailable;
use Redis;

/**
 * The descriptions the containers with mailcow-pm published (feature 015): the Redis hash
 * `PM_SERVICES` (service => description as JSON), written at the start of a container and once an
 * hour. They stay readable while a container is down. A port of upstream's RedisDescriptions.
 *
 * Unlike upstream, an unreachable shared store is not "no such service": it raises
 * SharedStoreUnavailable (`503 temporary-failure`), as everywhere in this API.
 */
class ServiceDescriptions
{
    public const KEY = 'PM_SERVICES';

    public function __construct(private readonly SharedStore $store) {}

    /**
     * Null for a service that never published a usable description.
     *
     * @throws SharedStoreUnavailable
     */
    public function find(string $service): ?ServiceDescription
    {
        if (preg_match(ServiceDescription::SERVICE, $service) !== 1) {
            return null;
        }

        $json = $this->store->run(fn (Redis $redis): mixed => $redis->hGet(self::KEY, $service));
        $description = is_string($json) ? ServiceDescription::parse($json) : null;

        return $description !== null && $description->service === $service ? $description : null;
    }

    /**
     * Every usable description, by service name.
     *
     * @return array<string, ServiceDescription>
     *
     * @throws SharedStoreUnavailable
     */
    public function all(): array
    {
        $entries = $this->store->run(fn (Redis $redis): mixed => $redis->hGetAll(self::KEY));
        $descriptions = [];

        foreach (is_array($entries) ? $entries : [] as $service => $json) {
            $description = ServiceDescription::parse((string) $json);

            if ($description !== null && $description->service === (string) $service) {
                $descriptions[$description->service] = $description;
            }
        }

        ksort($descriptions);

        return $descriptions;
    }
}
