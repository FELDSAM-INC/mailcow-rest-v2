<?php

/*
 * Runs upstream's Mailcow\ServiceSettings\Types over the parity table of feature 015 and prints
 * the results as JSON (scripts/legacy/generate-service-setting-type-goldens.sh).
 *
 *   php service-setting-types.php <Types.php of the tag> <cases.php>
 *
 * Per case: `supports`, `normalize` (null when upstream refuses the value), and for a value it
 * accepts the names of access data, the names and misfits the selected entry does not take, and
 * the choices of a choice definition. Strings that are not valid UTF-8 are written as
 * {"$b64": "..."}; the inputs are not repeated.
 */

[$typesFile, $casesFile] = [$argv[1] ?? '', $argv[2] ?? ''];

if (! is_file($typesFile) || ! is_file($casesFile)) {
    fwrite(STDERR, "usage: service-setting-types.php <Types.php> <cases.php>\n");
    exit(64);
}

require $typesFile;

$encode = function (mixed $value) use (&$encode): mixed {
    if (is_string($value)) {
        return mb_check_encoding($value, 'UTF-8') ? $value : ['$b64' => base64_encode($value)];
    }

    return is_array($value) ? array_map($encode, $value) : $value;
};

$types = new Mailcow\ServiceSettings\Types;
$results = [];

foreach (require $casesFile as $case) {
    ['id' => $id, 'definition' => $definition, 'value' => $value, 'info' => $info, 'selected' => $selected] = $case;

    $normalized = $types->normalize($definition, $value, $info);
    $result = ['supports' => $types->supports($definition), 'normalize' => $encode($normalized)];

    if (($definition['type'] ?? null) === 'choice') {
        $result['choices'] = $encode($types->choices($definition, $info));
    }

    if (is_string($normalized) && ($definition['type'] ?? null) === 'credentials') {
        $result['credentialKeys'] = $encode($types->credentialKeys($normalized));
        $result['unknownNames'] = $encode($types->unknownNames($definition, $normalized, $info, $selected));
        $result['misfits'] = $encode($types->misfits($definition, $normalized, $info, $selected));
    }

    $results[$id] = $result;
}

echo json_encode(['php' => PHP_VERSION, 'openssl' => OPENSSL_VERSION_TEXT, 'results' => $results], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
