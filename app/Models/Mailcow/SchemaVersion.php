<?php

namespace App\Models\Mailcow;

/**
 * mailcow `versions`: the row `db_schema` holds the schema version of the installation. Read only.
 *
 * @property string $application
 * @property string $version
 */
class SchemaVersion extends MailcowModel
{
    protected $table = 'versions';

    protected $primaryKey = 'application';

    protected $keyType = 'string';

    public $incrementing = false;

    public static function current(): ?string
    {
        $version = static::query()->whereKey('db_schema')->value('version');

        return is_string($version) ? $version : null;
    }

    /**
     * 2026-11 introduced source-based sync jobs and group-managed alias/sender rows. Every later
     * schema keeps them: 2026-12 (`16122026_1435`) only adds the table `service_settings`.
     */
    public static function hasNovember2026Features(): bool
    {
        return self::isAtLeast('02112026_1600');
    }

    /**
     * Whether the installation's schema is the given one or a later one. mailcow names a schema
     * `DDMMYYYY_HHMM`, which does not sort as text; a missing or malformed version is older than
     * every schema.
     */
    public static function isAtLeast(string $version): bool
    {
        $current = self::sortable(self::current());
        $wanted = self::sortable($version);

        return $current !== null && $wanted !== null && $current >= $wanted;
    }

    private static function sortable(?string $version): ?string
    {
        if ($version === null || preg_match('/^(\d{2})(\d{2})(\d{4})_(\d{4})$/', $version, $m) !== 1) {
            return null;
        }

        return $m[3].$m[2].$m[1].$m[4];
    }
}
