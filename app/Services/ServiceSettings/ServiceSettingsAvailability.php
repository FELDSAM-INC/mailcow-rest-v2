<?php

namespace App\Services\ServiceSettings;

use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Whether this installation offers service settings (feature 015,
 * specs/015-mailcow-2026-12/tasks.md "Rules for this feature"): it has the table
 * `service_settings`, which mailcow 2026-12 brings. The schema string is not looked at.
 *
 * Without the table every operation of the feature is refused the way the operations that need
 * mailcow 2026-11 are refused on older installations: `409` with `about:blank`. Whether a service
 * published settings (`404` otherwise) and whether its process manager answers (`reachable`) are
 * states of an installation that offers the feature, not refusals.
 */
class ServiceSettingsAvailability
{
    public const TABLE = 'service_settings';

    public function available(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * @throws ConflictHttpException `409 about:blank`
     */
    public function require(): void
    {
        if (! $this->available()) {
            throw new ConflictHttpException('Service settings require mailcow 2026-12.');
        }
    }
}
