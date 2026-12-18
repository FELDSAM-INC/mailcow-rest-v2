<?php

namespace Tests\Unit\ServiceSettings;

use App\Services\ServiceSettings\SettingTypes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Feature 015: the API checks and stores the values of service settings exactly as upstream's
 * `Mailcow\ServiceSettings\Types` does. The expected results are upstream's own answers for the
 * table tests/fixtures/legacy/service-setting-types/cases.php, written by
 * scripts/legacy/generate-service-setting-type-goldens.sh from the tag named below; a new upstream
 * release regenerates them.
 *
 * mailcow-pm checks the stored values again with its own rules (`Types.py`) and ignores a value of
 * another form. The API follows Types.php, the code that writes the table in the classic
 * interface: mailcow-pm is the laxer side for every type (it takes any `https` URL with a host,
 * any e-mail-shaped text, any plain name for a choice whose values are published), so a value the
 * API stores is one the container uses. The table records mailcow-pm's verdict for every accepted
 * value; the known exceptions are listed in PM_IGNORES and cannot be reached with the settings any
 * image publishes today.
 */
class SettingTypesParityTest extends TestCase
{
    private const TAG = '2026-12a';

    /**
     * Values Types.php accepts and mailcow-pm does not use, with the reason.
     */
    private const PM_IGNORES = [
        'choice-bool-values' => 'a choice listed as the JSON boolean true is "1" for PHP and "True" for Python',
        'choice-float-values' => 'mailcow-pm takes only strings and integers as listed choices',
        'credentials-not-utf8' => 'bytes that are not UTF-8 cannot be stored in the table, and JSON cannot carry them to this API',
    ];

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function cases(): array
    {
        $dir = __DIR__.'/../../fixtures/legacy/service-setting-types';
        $golden = json_decode((string) file_get_contents($dir.'/'.self::TAG.'.json'), true, 512, JSON_THROW_ON_ERROR);
        $sets = [];

        foreach (self::table($dir.'/cases.php') as $case) {
            $sets[$case['id']] = [$case, $golden['results'][$case['id']] ?? ['missing' => true]];
        }

        return $sets;
    }

    /**
     * The table, loaded in a scope of its own: the file works with local variables.
     *
     * @return list<array{id: string, definition: array<string, mixed>, value: mixed, info: array<string, mixed>, selected: string|null}>
     */
    private static function table(string $file): array
    {
        return require $file;
    }

    /**
     * @param  array{id: string, definition: array<string, mixed>, value: mixed, info: array<string, mixed>, selected: string|null}  $case
     * @param  array<string, mixed>  $expected
     */
    #[DataProvider('cases')]
    public function test_the_port_answers_as_upstream(array $case, array $expected): void
    {
        $this->assertArrayNotHasKey('missing', $expected, 'Regenerate the goldens: scripts/legacy/generate-service-setting-type-goldens.sh '.self::TAG);

        $types = new SettingTypes;
        $definition = $case['definition'];
        $normalized = $types->normalize($definition, $case['value'], $case['info']);

        $this->assertSame($expected['supports'], $types->supports($definition), 'supports');
        $this->assertSame(self::decode($expected['normalize']), $normalized, 'normalize');

        if (array_key_exists('choices', $expected)) {
            $this->assertSame($expected['choices'], $types->choices($definition, $case['info']), 'choices');
        }

        if (is_string($normalized) && ($definition['type'] ?? null) === 'credentials') {
            $this->assertSame(self::decode($expected['credentialKeys']), $types->credentialKeys($normalized), 'credentialKeys');
            $this->assertSame(self::decode($expected['unknownNames']), $types->unknownNames($definition, $normalized, $case['info'], $case['selected']), 'unknownNames');
            $this->assertSame(self::decode($expected['misfits']), $types->misfits($definition, $normalized, $case['info'], $case['selected']), 'misfits');
        }
    }

    public function test_the_table_covers_every_type_with_accepted_and_refused_values(): void
    {
        $seen = [];

        foreach (self::cases() as [$case, $expected]) {
            $type = (string) ($case['definition']['type'] ?? '');
            $seen[$type][$expected['normalize'] === null ? 'refused' : 'accepted'] = true;
        }

        foreach (SettingTypes::ALL as $type) {
            $this->assertArrayHasKey('accepted', $seen[$type] ?? [], $type);
            $this->assertArrayHasKey('refused', $seen[$type] ?? [], $type);
        }

        $this->assertGreaterThanOrEqual(250, count(self::cases()));
    }

    public function test_a_value_the_api_stores_is_one_the_process_manager_uses(): void
    {
        $ignored = [];

        foreach (self::cases() as $id => [, $expected]) {
            if ($expected['normalize'] !== null && ($expected['pmAccepts'] ?? null) !== true) {
                $ignored[] = $id;
            }
        }

        sort($ignored);
        $this->assertSame(array_keys(self::PM_IGNORES), $ignored);
    }

    /** A value that is refused holds what would break a line of an environment-style file. */
    public function test_line_breaks_and_control_characters_never_reach_a_stored_single_line_value(): void
    {
        $types = new SettingTypes;

        foreach (['bool', 'hosts', 'url', 'email', 'text', 'secret'] as $type) {
            foreach (["a\nb", "a\rb", "a\0b", "a\x1bb", "a\x7fb"] as $value) {
                $this->assertNull($types->normalize(['type' => $type], $value), $type.' '.bin2hex($value));
            }
        }

        // Access data is lines by design: a line break starts the next name, which is why the API
        // checks every pair on its own before it joins them (ServiceSettingsInput).
        $this->assertSame("A=x\nB=y", $types->normalize(['type' => 'credentials'], "A=x\nB=y"));
        $this->assertNull($types->normalize(['type' => 'credentials'], "A=x\rB=y"));
        $this->assertNull($types->normalize(['type' => 'credentials'], 'A=x y'));
    }

    private static function decode(mixed $value): mixed
    {
        if (is_array($value) && array_keys($value) === ['$b64']) {
            return base64_decode((string) $value['$b64'], true);
        }

        return is_array($value) ? array_map(self::decode(...), $value) : $value;
    }
}
