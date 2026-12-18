<?php

namespace App\Services\ServiceSettings;

/**
 * The checks for the values of service settings (feature 015): a port of upstream's
 * `Mailcow\ServiceSettings\Types` (data/web/inc/lib/mailcow/ServiceSettings/Types.php, mailcow
 * 2026-12a), kept rule for rule so that this API stores exactly what the classic interface
 * stores. Which settings a service has and of which type they are says the description its
 * container publishes; this class only knows what a type allows.
 *
 * tests/Unit/ServiceSettings/SettingTypesParityTest.php compares every method with upstream's own
 * answers. Change a rule here only together with a regenerated table.
 *
 * Copyright (c) The mailcow team and contributors (GPL-3.0), ported for this API.
 */
class SettingTypes
{
    public const BOOL = 'bool';

    public const HOSTS = 'hosts';

    public const URL = 'url';

    public const EMAIL = 'email';

    public const TEXT = 'text';

    /** One of `values`, or of the entries the description holds under `values_from`. */
    public const CHOICE = 'choice';

    /** Write-only: the API never returns the value. */
    public const SECRET = 'secret';

    public const PEM = 'pem';

    /**
     * KEY=value lines, write-only, values without spaces, single quotes and backslashes;
     * `names_from` names the entry of the description that maps the value of the setting
     * `selected_by` to its fields (`fields`: name => type).
     */
    public const CREDENTIALS = 'credentials';

    public const ALL = [self::BOOL, self::HOSTS, self::URL, self::EMAIL, self::TEXT, self::CHOICE, self::SECRET, self::PEM, self::CREDENTIALS];

    /** Types whose values are never returned. */
    public const WRITE_ONLY = [self::SECRET, self::CREDENTIALS];

    public const CREDENTIAL_NAME = '/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D';

    /** What a credential value must not hold: whitespace, control characters, `'` and `\`. */
    public const CREDENTIAL_VALUE_FORBIDDEN = '/[\s\x00-\x1f\x7f\'\\\\]/';

    public const CREDENTIAL_VALUE_MAX = 1024;

    public const CREDENTIALS_MAX = 50;

    public const SINGLE_LINE_MAX = 2048;

    public const PEM_MAX = 65535;

    private const CERTIFICATE = '/-----BEGIN CERTIFICATE-----\n[A-Za-z0-9+\/=\n]+\n-----END CERTIFICATE-----/';

    private const HOST_LABEL = '[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?';

    /** A name, a wildcard name (*.example.org) or name.* (the name in every mail domain). */
    private const HOST = '/^(\*\.'.self::HOST_LABEL.'(\.'.self::HOST_LABEL.')+|'.self::HOST_LABEL.'(\.'.self::HOST_LABEL.')*(\.\*)?)$/D';

    private const CHOICE_VALUE = '/^[A-Za-z0-9][A-Za-z0-9._-]*$/D';

    /** Value of a text field of access data: names, IDs, hosts, regions. */
    private const CREDENTIAL_TEXT = '/^([A-Za-z0-9_][A-Za-z0-9._~:+=@,-]*)?$/D';

    /**
     * @param  array<string, mixed>  $definition
     */
    public function supports(array $definition): bool
    {
        return in_array($definition['type'] ?? null, self::ALL, true);
    }

    /**
     * The values of a choice, null when nothing lists them.
     *
     * @param  array<string, mixed>  $definition
     * @param  array<mixed>  $info  what the service published next to its settings
     * @return list<string>|null
     */
    public function choices(array $definition, array $info): ?array
    {
        $values = $definition['values'] ?? null;
        $from = $definition['values_from'] ?? null;

        if (! is_array($values) && is_string($from) && is_array($info[$from] ?? null)) {
            $values = array_is_list($info[$from]) ? $info[$from] : array_keys($info[$from]);
        }

        if (! is_array($values)) {
            return null;
        }

        return array_values(array_filter(
            array_map('strval', array_filter($values, 'is_scalar')),
            fn (string $value): bool => preg_match(self::CHOICE_VALUE, $value) === 1,
        ));
    }

    /**
     * The names of normalized access data, without the values.
     *
     * @return list<string>
     */
    public function credentialKeys(string $value): array
    {
        return array_values(array_filter(array_map(fn (string $line): string => explode('=', $line, 2)[0], explode("\n", $value)), self::notEmpty(...)));
    }

    /**
     * Names in normalized access data the selected entry does not take, for example fields the
     * chosen DNS API does not have. Nothing limits the names without `names_from` or while the
     * selecting value is not known.
     *
     * @param  array<string, mixed>  $definition
     * @param  array<mixed>  $info
     * @return list<string>
     */
    public function unknownNames(array $definition, string $value, array $info, ?string $selected): array
    {
        $fields = $this->fields($definition, $info, $selected);

        return $fields === null ? [] : array_values(array_diff($this->credentialKeys($value), array_map('strval', array_keys($fields))));
    }

    /**
     * Names in normalized access data whose value does not fit the type of their field in the
     * selected entry: `url` takes an https URL, `text` letters, digits and `. _ ~ : + = @ , -`.
     *
     * @param  array<string, mixed>  $definition
     * @param  array<mixed>  $info
     * @return array<string, string> name => type of the field
     */
    public function misfits(array $definition, string $value, array $info, ?string $selected): array
    {
        $fields = $this->fields($definition, $info, $selected) ?? [];
        $misfits = [];

        foreach (array_filter(explode("\n", $value), self::notEmpty(...)) as $line) {
            [$name, $field] = explode('=', $line, 2) + [1 => ''];
            $type = $fields[$name] ?? null;

            if (($type === self::URL && $field !== '' && $this->normalize(['type' => self::URL], $field) !== $field)
                || ($type === self::TEXT && preg_match(self::CREDENTIAL_TEXT, $field) !== 1)) {
                $misfits[$name] = $type;
            }
        }

        return $misfits;
    }

    /**
     * name => type of the fields of the selected entry (`names_from`), null when nothing limits
     * the names.
     *
     * @param  array<string, mixed>  $definition
     * @param  array<mixed>  $info
     * @return array<mixed>|null
     */
    public function fields(array $definition, array $info, ?string $selected): ?array
    {
        $from = $definition['names_from'] ?? null;

        if (! is_string($from) || $selected === null || ! is_array($info[$from] ?? null)) {
            return null;
        }

        $entry = $info[$from][$selected] ?? null;

        return is_array($entry) && is_array($entry['fields'] ?? null) ? $entry['fields'] : [];
    }

    /**
     * The value as mailcow.conf writes it, null when it is not valid for the type.
     *
     * @param  array<string, mixed>  $definition
     * @param  array<mixed>  $info
     */
    public function normalize(array $definition, mixed $value, array $info = []): ?string
    {
        $type = $definition['type'] ?? null;

        if (is_array($value) && $type === self::HOSTS) {
            if (count(array_filter($value, 'is_scalar')) !== count($value)) {
                return null;
            }

            $value = implode(',', array_map('strval', $value));
        }

        if (is_bool($value)) {
            $value = $value ? 'y' : 'n';
        }

        if (! is_scalar($value)) {
            return null;
        }

        if ($type === self::PEM) {
            return $this->pem((string) $value);
        }

        if ($type === self::CREDENTIALS) {
            return $this->credentials((string) $value);
        }

        $value = trim((string) $value);

        if (strlen($value) > self::SINGLE_LINE_MAX || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            return null;
        }

        switch ($type) {
            case self::BOOL:
                $value = strtolower($value);

                if (in_array($value, ['y', 'yes', '1', 'true'], true)) {
                    return 'y';
                }

                return in_array($value, ['n', 'no', '0', 'false'], true) ? 'n' : null;
            case self::CHOICE:
                foreach ($this->choices($definition, $info) ?? [] as $choice) {
                    if (strcasecmp($choice, $value) === 0) {
                        return $choice;
                    }
                }

                return null;
            case self::HOSTS:
                $hosts = array_values(array_filter(array_map('trim', explode(',', strtolower($value))), self::notEmpty(...)));

                foreach ($hosts as $host) {
                    if (strlen($host) > 253 || preg_match(self::HOST, $host) !== 1) {
                        return null;
                    }
                }

                return implode(',', $hosts);
            case self::URL:
                if ($value === '') {
                    return '';
                }

                return (filter_var($value, FILTER_VALIDATE_URL) !== false && str_starts_with(strtolower($value), 'https://')
                    && preg_match('/[\s"\'`\\\\]/', $value) !== 1 && preg_match('#/\.\.?(/|\?|\#|$)|%2e#i', $value) !== 1) ? $value : null;
            case self::EMAIL:
                return (filter_var($value, FILTER_VALIDATE_EMAIL) !== false && preg_match('/^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+$/D', $value) === 1)
                    ? $value : null;
            case self::TEXT:
                return preg_match('/^[A-Za-z0-9._~:+\/=-]{0,256}$/', $value) === 1 ? $value : null;
            case self::SECRET:
                return preg_match('/^([A-Za-z0-9_+\/=-]{8,512})?$/', $value) === 1 ? $value : null;
        }

        return null;
    }

    /** Upstream filters with `strlen`: everything but the empty string stays. */
    private static function notEmpty(string $value): bool
    {
        return $value !== '';
    }

    /** One or more certificates in PEM form, nothing else (a CA certificate, never a key). */
    private function pem(string $value): ?string
    {
        $value = trim(str_replace("\r", '', $value));

        if ($value === '') {
            return '';
        }

        if (strlen($value) > self::PEM_MAX || preg_match_all(self::CERTIFICATE, $value, $matches) < 1 || count($matches[0]) > 10
            || trim((string) preg_replace(self::CERTIFICATE, '', $value)) !== '') {
            return null;
        }

        foreach ($matches[0] as $certificate) {
            if (@openssl_x509_read($certificate) === false) {
                return null;
            }
        }

        return implode("\n", $matches[0]);
    }

    /** KEY=value lines as in data/conf/acme/dns-01.conf. */
    private function credentials(string $value): ?string
    {
        $lines = [];

        foreach (preg_split('/\r?\n/', $value) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (preg_match('/^([A-Za-z_][A-Za-z0-9_]{0,63})\s*=\s*(.*)$/', $line, $match) !== 1
                || strlen($match[2]) > self::CREDENTIAL_VALUE_MAX || preg_match(self::CREDENTIAL_VALUE_FORBIDDEN, $match[2]) === 1) {
                return null;
            }

            $lines[] = $match[1].'='.$match[2];
        }

        return count($lines) <= self::CREDENTIALS_MAX ? implode("\n", $lines) : null;
    }
}
