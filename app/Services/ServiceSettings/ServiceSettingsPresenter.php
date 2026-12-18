<?php

namespace App\Services\ServiceSettings;

/**
 * The representation of a service's settings (contract `ServiceSetting`, feature 015), combined as
 * upstream's SettingsService::get() combines them: the description says which settings exist, the
 * table what an interface stored, and the running service what it uses.
 *
 * A value of a secret or of access data never enters the representation: neither the stored one
 * nor a reported one. The same holds for a setting the service lists under `secrets`, whatever its
 * type.
 */
class ServiceSettingsPresenter
{
    /**
     * The entry upstream's interface puts first in a published list (DnsProviders::FIRST); the
     * others follow by name.
     */
    private const FIRST = ['dns_apis' => 'dns_servercow'];

    private const FIELD_TYPES = [SettingTypes::TEXT, SettingTypes::SECRET, SettingTypes::URL];

    public function __construct(
        private readonly SettingTypes $types,
        private readonly ServiceSettingsInput $input,
    ) {}

    /**
     * @param  array<string, string>  $stored
     * @param  array<string, mixed>|null  $status  the answer of the process manager, null when it did not answer
     * @return list<array<string, mixed>>
     */
    public function settings(ServiceDescription $description, array $stored, ?array $status): array
    {
        $reported = $status !== null && is_array($status['settings'] ?? null) ? $status['settings'] : [];
        $settings = [];

        foreach ($this->input->definitions($description) as $name => $definition) {
            $type = (string) $definition['type'];
            $current = is_array($reported[$name] ?? null) ? $reported[$name] : null;
            $writeOnly = in_array($type, SettingTypes::WRITE_ONLY, true);
            $hidden = $writeOnly || $description->isSecret($name);
            $isStored = array_key_exists($name, $stored);

            if ($isStored) {
                $value = $stored[$name];
                $source = 'interface';
                $applied = ($current['source'] ?? null) === 'service'
                    && ($hidden ? ($current['set'] ?? null) === ($value !== '') : ($current['value'] ?? null) === $value);
            } else {
                $value = is_string($current['value'] ?? null) ? $current['value'] : null;
                $source = $current === null ? null : (($current['source'] ?? null) === 'global' ? 'global' : 'mailcowConf');
                $applied = ($current['source'] ?? null) !== 'service';
            }

            $setting = ['name' => $name, 'type' => $type];

            if (! $writeOnly) {
                $setting['value'] = $hidden ? null : self::typed($type, $value);
            }

            $setting += ['source' => $source, 'applied' => $status === null ? null : $applied];

            if ($type === SettingTypes::CHOICE) {
                $setting['choices'] = $this->choices($definition, $description->info);
            }

            if ($writeOnly) {
                $setting['isSet'] = $isStored ? $stored[$name] !== '' : (bool) ($current['set'] ?? false);
            }

            if ($type === SettingTypes::CREDENTIALS) {
                $setting['names'] = $isStored ? $this->types->credentialKeys($stored[$name]) : [];
                $setting['selectedBy'] = is_string($definition['selected_by'] ?? null) ? $definition['selected_by'] : null;
                $setting['fieldSets'] = self::fieldSets($definition, $description->info);
            }

            $settings[] = $setting;
        }

        return $settings;
    }

    /** The stored or reported text in the JSON form of the type. */
    private static function typed(string $type, ?string $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            // As the classic interface reads a value of mailcow.conf.
            SettingTypes::BOOL => preg_match('/^(y|yes)$/i', $value) === 1,
            SettingTypes::HOSTS => array_values(array_filter(array_map('trim', explode(',', $value)), fn (string $host): bool => $host !== '')),
            default => $value,
        };
    }

    /**
     * The choices in the order the classic page presents them: as the service lists them, or,
     * when they come from a published list with names, by name with upstream's first entry first.
     *
     * @param  array<string, mixed>  $definition
     * @param  array<mixed>  $info
     * @return list<array{value: string, label: string|null}>
     */
    private function choices(array $definition, array $info): array
    {
        $from = ! is_array($definition['values'] ?? null) && is_string($definition['values_from'] ?? null) ? $definition['values_from'] : null;
        $entries = $from !== null && is_array($info[$from] ?? null) && ! array_is_list($info[$from]) ? $info[$from] : null;
        $choices = [];

        foreach ($this->types->choices($definition, $info) ?? [] as $value) {
            $choices[] = ['value' => $value, 'label' => $entries === null ? null : self::label($entries[$value] ?? null)];
        }

        if ($entries !== null) {
            $first = self::FIRST[$from] ?? null;
            usort($choices, fn (array $a, array $b): int => [$a['value'] !== $first, mb_strtolower($a['label'] ?? $a['value']), $a['value']] <=> [$b['value'] !== $first, mb_strtolower($b['label'] ?? $b['value']), $b['value']]);
        }

        return $choices;
    }

    /** The name of a published entry on one line, as upstream's DnsProviders reads it. */
    private static function label(mixed $entry): ?string
    {
        if (! is_array($entry) || ! is_string($entry['name'] ?? null)) {
            return null;
        }

        $name = trim((string) preg_replace('/[\x00-\x1f\x7f\s]+/u', ' ', $entry['name']));

        return $name === '' || mb_strlen($name) > 64 ? null : $name;
    }

    /**
     * The fields per value of the selecting setting, null when nothing limits the names.
     *
     * @param  array<string, mixed>  $definition
     * @param  array<mixed>  $info
     * @return list<array{selection: string, fields: list<array{name: string, type: string}>}>|null
     */
    private static function fieldSets(array $definition, array $info): ?array
    {
        $from = $definition['names_from'] ?? null;

        if (! is_string($from) || ! is_array($info[$from] ?? null)) {
            return null;
        }

        $sets = [];

        foreach ($info[$from] as $selection => $entry) {
            $fields = [];

            foreach (is_array($entry) && is_array($entry['fields'] ?? null) ? $entry['fields'] : [] as $name => $type) {
                if (preg_match(SettingTypes::CREDENTIAL_NAME, (string) $name) === 1) {
                    // A type this API does not know has no rule of its own: shown like a secret.
                    $fields[] = ['name' => (string) $name, 'type' => in_array($type, self::FIELD_TYPES, true) ? $type : SettingTypes::SECRET];
                }
            }

            $sets[] = ['selection' => (string) $selection, 'fields' => $fields];
        }

        return $sets;
    }
}
