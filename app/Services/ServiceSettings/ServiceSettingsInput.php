<?php

namespace App\Services\ServiceSettings;

use App\Exceptions\ValidationProblemException;
use App\Support\Http\FieldViolations;

/**
 * Turns the `values` of a settings change (contract `ServiceSettingsPatch`) into what is stored
 * (feature 015). The value of each setting comes in the JSON form of its type: a boolean, a list of
 * host names, a string, or a list of named values for access data. SettingTypes, the port of
 * upstream's Types.php, decides what is valid and how it is stored; this class adds what a typed
 * request needs: one violation per bad entry, at the path of that entry, for every bad entry at
 * once (docs/conventions.md; legacy stops at the first).
 *
 * Access data is the one type whose stored form is lines. Every pair is checked on its own before
 * the lines are joined, so a value can never start a second line.
 *
 * No violation carries a sent value, and a name of another form than a setting's is not repeated
 * either: a client may have put a secret in its place.
 */
class ServiceSettingsInput
{
    private const MESSAGES = [
        'serviceHostName' => 'Not a host name, a wildcard name (*.example.org) or name.*.',
        'httpsUrl' => 'Must be an https URL.',
        'email' => 'Not a valid e-mail address.',
        'serviceText' => 'Only letters, digits and . _ ~ : + / = - are allowed, 256 at most.',
        'serviceSecret' => 'Must be 8 to 512 letters, digits and _ + / = -.',
        'pemCertificates' => 'Must be one to ten certificates in PEM form and nothing else.',
        'credentialName' => 'Must start with a letter or _ and hold letters, digits and _ only, 64 at most.',
        'credentialValue' => 'Must not contain whitespace, control characters, single quotes or backslashes.',
        'credentialText' => 'Only letters, digits and . _ ~ : + = @ , - are allowed.',
        'singleLine' => 'Must not contain line breaks or other control characters.',
        'settingName' => 'The names of settings are upper-case letters, digits and _.',
    ];

    private const FORMATS = [
        SettingTypes::URL => 'httpsUrl',
        SettingTypes::EMAIL => 'email',
        SettingTypes::TEXT => 'serviceText',
        SettingTypes::SECRET => 'serviceSecret',
    ];

    public function __construct(private readonly SettingTypes $types) {}

    /**
     * The settings of the description this API can show and change: those of a known type whose
     * name fits the table.
     *
     * @return array<string, array<string, mixed>>
     */
    public function definitions(ServiceDescription $description): array
    {
        return array_filter(
            $description->settings,
            fn (array $definition, string $name): bool => $this->types->supports($definition) && strlen($name) <= 64,
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * The settings whose value a credentials entry of this request needs to know and that the
     * request does not carry itself.
     *
     * @param  array<int|string, mixed>  $values
     * @return list<string>
     */
    public function selectors(ServiceDescription $description, array $values): array
    {
        $definitions = $this->definitions($description);
        $selectors = [];

        foreach ($values as $name => $value) {
            $definition = $definitions[(string) $name] ?? null;
            $selector = $definition['selected_by'] ?? null;

            if ($value !== null && ($definition['type'] ?? null) === SettingTypes::CREDENTIALS && is_string($selector) && ! array_key_exists($selector, $values)) {
                $selectors[] = $selector;
            }
        }

        return array_values(array_unique($selectors));
    }

    /**
     * @param  array<int|string, mixed>  $values  the `values` member as sent
     * @param  array<string, string>  $stored  what is stored for the service now
     * @param  callable(string): ?string  $reported  the value the running service reports for a setting, null when unknown
     * @return array{set: array<string, string>, reset: list<string>}
     *
     * @throws ValidationProblemException `422` naming every bad entry
     */
    public function resolve(ServiceDescription $description, array $values, array $stored, callable $reported): array
    {
        $definitions = $this->definitions($description);
        $violations = new FieldViolations;
        $set = [];
        $reset = [];
        $pairs = [];
        $malformedNames = false;

        foreach ($values as $name => $value) {
            $name = (string) $name;

            if (preg_match(ServiceDescription::SETTING, $name) !== 1 || strlen($name) > 64) {
                $malformedNames = true;

                continue;
            }

            $path = 'values.'.$name;

            if (! isset($definitions[$name])) {
                $violations->add($path, 'unknownField', [], 'The service does not publish this setting.');
            } elseif ($value === null) {
                $reset[] = $name;
            } elseif ($definitions[$name]['type'] === SettingTypes::CREDENTIALS) {
                [$normalized, $pairs[$name]] = $this->credentials($path, $definitions[$name], $value, $violations);

                if ($normalized !== null) {
                    $set[$name] = $normalized;
                }
            } elseif (($normalized = $this->value($path, $definitions[$name], $value, $description->info, $violations)) !== null) {
                $set[$name] = $normalized;
            }
        }

        if ($malformedNames) {
            $violations->add('values', 'invalidFormat', ['format' => 'settingName'], self::MESSAGES['settingName']);
        }

        foreach ($pairs as $name => $list) {
            $this->fieldsOfSelection('values.'.$name, $definitions[$name], $list, $description->info, $values, $set, $stored, $reported, $violations);
        }

        $violations->throwIfAny();

        return ['set' => $set, 'reset' => $reset];
    }

    /**
     * A value of every type but access data, as mailcow.conf writes it; null after a violation.
     *
     * @param  array<string, mixed>  $definition
     * @param  array<mixed>  $info
     */
    private function value(string $path, array $definition, mixed $value, array $info, FieldViolations $violations): ?string
    {
        $type = $definition['type'];

        if ($type === SettingTypes::BOOL) {
            if (! is_bool($value)) {
                $violations->add($path, 'invalidType', ['expected' => 'boolean']);

                return null;
            }

            return $this->types->normalize($definition, $value);
        }

        if ($type === SettingTypes::HOSTS) {
            return $this->hosts($path, $definition, $value, $violations);
        }

        if (! is_string($value)) {
            $violations->add($path, 'invalidType', ['expected' => 'string']);

            return null;
        }

        if ($type === SettingTypes::PEM) {
            if (strlen(trim(str_replace("\r", '', $value))) > SettingTypes::PEM_MAX) {
                $violations->add($path, 'tooLong', ['max' => SettingTypes::PEM_MAX]);

                return null;
            }

            return $this->types->normalize($definition, $value) ?? $this->invalid($path, 'pemCertificates', $violations);
        }

        $trimmed = trim($value);

        if (strlen($trimmed) > SettingTypes::SINGLE_LINE_MAX) {
            $violations->add($path, 'tooLong', ['max' => SettingTypes::SINGLE_LINE_MAX]);

            return null;
        }

        if (preg_match('/[\x00-\x1f\x7f]/', $trimmed) === 1) {
            return $this->invalid($path, 'singleLine', $violations);
        }

        $normalized = $this->types->normalize($definition, $value, $info);

        if ($normalized !== null) {
            return $normalized;
        }

        if ($type === SettingTypes::CHOICE) {
            $violations->add($path, 'notInList', ['allowed' => $this->types->choices($definition, $info) ?? []], 'Not one of the choices of this setting.');

            return null;
        }

        return $this->invalid($path, self::FORMATS[$type], $violations);
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function hosts(string $path, array $definition, mixed $value, FieldViolations $violations): ?string
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $violations->add($path, 'invalidType', ['expected' => 'array']);

            return null;
        }

        $valid = true;

        foreach ($value as $i => $host) {
            if (! is_string($host)) {
                $violations->add("{$path}.{$i}", 'invalidType', ['expected' => 'string']);
                $valid = false;

                continue;
            }

            // One entry is one name: upstream would split an entry at its commas and drop an empty one.
            $one = $this->types->normalize($definition, [$host]);

            if ($one === null || $one === '' || str_contains($one, ',')) {
                $this->invalid("{$path}.{$i}", 'serviceHostName', $violations);
                $valid = false;
            }
        }

        if (! $valid) {
            return null;
        }

        $normalized = $this->types->normalize($definition, $value);

        if ($normalized === null) {
            $violations->add($path, 'tooLong', ['max' => SettingTypes::SINGLE_LINE_MAX]);
        }

        return $normalized;
    }

    /**
     * Access data as its lines, null after a violation, and the pairs that are valid on their own
     * (`[index, name, value]`) for the check against the fields of the selected entry.
     *
     * @param  array<string, mixed>  $definition
     * @return array{string|null, list<array{int, string, string}>}
     */
    private function credentials(string $path, array $definition, mixed $value, FieldViolations $violations): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $violations->add($path, 'invalidType', ['expected' => 'array']);

            return [null, []];
        }

        if (count($value) > SettingTypes::CREDENTIALS_MAX) {
            $violations->add($path, 'tooMany', ['max' => SettingTypes::CREDENTIALS_MAX]);

            return [null, []];
        }

        $pairs = [];
        $seen = [];
        $valid = true;

        foreach ($value as $i => $item) {
            $at = "{$path}.{$i}";

            if (! is_array($item) || ($item !== [] && array_is_list($item))) {
                $violations->add($at, 'invalidType', ['expected' => 'object']);
                $valid = false;

                continue;
            }

            if (array_diff(array_map('strval', array_keys($item)), ['name', 'value']) !== []) {
                // The member is not named: it may hold what the client meant as the value.
                $violations->add($at, 'unknownField', [], 'A credential has the members name and value only.');
                $valid = false;

                continue;
            }

            $complete = true;

            foreach (['name', 'value'] as $member) {
                if (! isset($item[$member])) {
                    $violations->add("{$at}.{$member}", 'required');
                    $complete = false;
                } elseif (! is_string($item[$member])) {
                    $violations->add("{$at}.{$member}", 'invalidType', ['expected' => 'string']);
                    $complete = false;
                }
            }

            if (! $complete) {
                $valid = false;

                continue;
            }

            ['name' => $name, 'value' => $field] = $item;
            $pairValid = true;

            if (preg_match(SettingTypes::CREDENTIAL_NAME, $name) !== 1) {
                $this->invalid("{$at}.name", 'credentialName', $violations);
                $pairValid = false;
            } elseif (isset($seen[$name])) {
                $violations->add("{$at}.name", 'duplicate', ['duplicateOf' => "{$path}.{$seen[$name]}.name"], 'This name is sent twice.');
                $pairValid = false;
            } else {
                $seen[$name] = $i;
            }

            if (strlen($field) > SettingTypes::CREDENTIAL_VALUE_MAX) {
                $violations->add("{$at}.value", 'tooLong', ['max' => SettingTypes::CREDENTIAL_VALUE_MAX]);
                $pairValid = false;
            } elseif (preg_match(SettingTypes::CREDENTIAL_VALUE_FORBIDDEN, $field) === 1) {
                $this->invalid("{$at}.value", 'credentialValue', $violations);
                $pairValid = false;
            }

            if ($pairValid) {
                $pairs[] = [$i, $name, $field];
            } else {
                $valid = false;
            }
        }

        if (! $valid) {
            return [null, $pairs];
        }

        $lines = implode("\n", array_map(fn (array $pair): string => $pair[1].'='.$pair[2], $pairs));
        $normalized = $this->types->normalize($definition, $lines);

        // The pairs were checked one by one with upstream's own rules, so its check of the lines
        // must agree and change nothing. If it ever does not, the value is not stored.
        if ($normalized !== $lines) {
            $this->invalid($path, 'credentialValue', $violations);

            return [null, $pairs];
        }

        return [$normalized, $pairs];
    }

    /**
     * Upstream's SettingsService::save(): the names must be fields of the entry the selecting
     * setting names, and a `url` or `text` field takes a value of its type. The selecting value is
     * the one of this request, else the stored one, else the one the running service reports;
     * while none is known the names are not limited.
     *
     * @param  array<string, mixed>  $definition
     * @param  list<array{int, string, string}>  $pairs
     * @param  array<mixed>  $info
     * @param  array<int|string, mixed>  $values
     * @param  array<string, string>  $set
     * @param  array<string, string>  $stored
     * @param  callable(string): ?string  $reported
     */
    private function fieldsOfSelection(string $path, array $definition, array $pairs, array $info, array $values, array $set, array $stored, callable $reported, FieldViolations $violations): void
    {
        $selector = $definition['selected_by'] ?? null;
        $selected = null;

        if (is_string($selector)) {
            if (array_key_exists($selector, $values)) {
                if ($values[$selector] === null) {
                    // mailcow.conf decides again, and its value is not known before the service reloads.
                    $violations->add($path, 'conflictsWith', ['field' => 'values.'.$selector], 'Access data cannot be set while the setting that selects its fields is reset.');

                    return;
                }

                if (! isset($set[$selector])) {
                    // The selecting value of this request is invalid and named already.
                    return;
                }

                $selected = $set[$selector];
            } else {
                $selected = $stored[$selector] ?? $reported($selector);
            }
        }

        $fields = $this->types->fields($definition, $info, $selected);

        if ($fields === null) {
            return;
        }

        $allowed = array_map('strval', array_keys($fields));

        foreach ($pairs as [$i, $name, $field]) {
            $line = $name.'='.$field;

            if ($this->types->unknownNames($definition, $line, $info, $selected) !== []) {
                $violations->add("{$path}.{$i}.name", 'notInList', ['allowed' => $allowed], 'Not a field of the selected entry.');

                continue;
            }

            $misfit = $this->types->misfits($definition, $line, $info, $selected)[$name] ?? null;

            if ($misfit !== null) {
                $this->invalid("{$path}.{$i}.value", $misfit === SettingTypes::URL ? 'httpsUrl' : 'credentialText', $violations);
            }
        }
    }

    private function invalid(string $path, string $format, FieldViolations $violations): null
    {
        $violations->add($path, 'invalidFormat', ['format' => $format], self::MESSAGES[$format]);

        return null;
    }
}
