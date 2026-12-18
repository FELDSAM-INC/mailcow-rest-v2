<?php

namespace App\Services\ServiceSettings;

use App\Support\Http\ETag;
use Illuminate\Support\Facades\DB;

/**
 * SQL for mailcow's table `service_settings` (service, name => value), which mailcow-pm reads in
 * the containers (feature 015). The statements are upstream's (SettingsRepository): an upsert per
 * value and a delete per name, for one service; the scope `global` and other services are never
 * touched. Values of secrets are stored as text, as upstream stores them.
 */
class ServiceSettingsRepository
{
    /**
     * name => value set for the service. With $lock the rows are locked until the transaction
     * ends, so that the version check and the write see the same values.
     *
     * @return array<string, string>
     */
    public function stored(string $service, bool $lock = false): array
    {
        $query = DB::table(ServiceSettingsAvailability::TABLE)->where('service', $service)->orderBy('name');
        $rows = ($lock ? $query->lockForUpdate() : $query)->get(['name', 'value']);
        $stored = [];

        foreach ($rows as $row) {
            $stored[(string) $row->name] = (string) $row->value;
        }

        return $stored;
    }

    /**
     * Stores and removes values of one service. Call it inside a transaction.
     *
     * @param  array<string, string>  $set  name => value
     * @param  list<string>  $remove
     */
    public function write(string $service, array $set, array $remove): void
    {
        foreach ($set as $name => $value) {
            DB::statement(
                'INSERT INTO `service_settings` (`service`, `name`, `value`) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
                [$service, $name, $value],
            );
        }

        foreach ($remove as $name) {
            DB::table(ServiceSettingsAvailability::TABLE)->where('service', $service)->where('name', $name)->delete();
        }
    }

    /**
     * The version tag of the stored values: an HMAC keyed with the app key (ETag::of), because the
     * values include secrets and a plain hash would let them be guessed.
     *
     * @param  array<string, string>  $stored
     */
    public static function tag(string $service, array $stored): string
    {
        ksort($stored);

        return ETag::of(['serviceSettings', $service, $stored]);
    }
}
