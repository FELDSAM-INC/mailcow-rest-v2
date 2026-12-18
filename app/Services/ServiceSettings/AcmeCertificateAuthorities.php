<?php

namespace App\Services\ServiceSettings;

use App\Support\Http\ListQuery;

/**
 * The certificate authorities of the ACME page (feature 015): one JSON file per authority in
 * mailcow's `data/web/inc/lib/mailcow/ServiceSettings/AcmeProviders`, read through the read-only
 * mount of `data/web/inc` (`RESTV2_MAILCOW_INC_DIR`) on every request. A port of upstream's
 * AcmeProviders::parse(): a file it would leave out is left out here.
 *
 * The directory belongs to another system, so its files are input: only regular files with the
 * extension `.json` are read, at most MAX_FILES of at most MAX_BYTES each, decoded with a shallow
 * depth limit and checked member by member. A bad file is skipped and never fails the request.
 * Without the mount the list holds the one authority upstream ships.
 */
class AcmeCertificateAuthorities
{
    public const DEFAULT = 'letsencrypt';

    public const MAX_FILES = 100;

    public const MAX_BYTES = 16384;

    private const DIRECTORY = 'lib/mailcow/ServiceSettings/AcmeProviders';

    private const EAB = ['none', 'optional', 'required'];

    private const MEMBERS = ['name', 'directory', 'eab', 'test', 'website'];

    /** Upstream's AcmeProviders/letsencrypt.json (mailcow 2026-12a). */
    private const SHIPPED = [
        'id' => 'letsencrypt',
        'name' => "Let's Encrypt",
        'directoryUrl' => 'https://acme-v02.api.letsencrypt.org/directory',
        'externalAccountBinding' => 'none',
        'test' => false,
        'websiteUrl' => 'https://letsencrypt.org',
        'isDefault' => true,
    ];

    /**
     * @return array{data: list<array<string, mixed>>, meta: array{total: int, limit: int, offset: int}}
     */
    public function list(ListQuery $query): array
    {
        $authorities = $this->all();

        if ($query->search !== null) {
            $needle = mb_strtolower($query->search);
            $authorities = array_values(array_filter($authorities, fn (array $a): bool => str_contains(mb_strtolower($a['id']), $needle) || str_contains(mb_strtolower($a['name']), $needle)));
        }

        usort($authorities, fn (array $a, array $b): int => $query->sort === 'id'
            ? strcmp($a['id'], $b['id'])
            : [mb_strtolower($a['name']), $a['id']] <=> [mb_strtolower($b['name']), $b['id']]);

        if ($query->order === 'desc') {
            $authorities = array_reverse($authorities);
        }

        return ['data' => array_slice($authorities, $query->offset, $query->limit), 'meta' => $query->meta(count($authorities))];
    }

    /**
     * @return list<array{id: string, name: string, directoryUrl: string, externalAccountBinding: string, test: bool, websiteUrl: string|null, isDefault: bool}>
     */
    public function all(): array
    {
        $directory = self::directory();

        if ($directory === null) {
            return [self::SHIPPED];
        }

        $files = glob($directory.'/*.json') ?: [];
        sort($files);
        $authorities = [];

        foreach (array_slice($files, 0, self::MAX_FILES) as $file) {
            $authority = self::read($file);

            if ($authority !== null) {
                $authorities[] = $authority;
            }
        }

        return $authorities;
    }

    /**
     * @return array{id: string, name: string, directoryUrl: string, externalAccountBinding: string, test: bool, websiteUrl: string|null, isDefault: bool}|null
     */
    private static function read(string $file): ?array
    {
        if (is_link($file) || ! is_file($file)) {
            return null;
        }

        $size = @filesize($file);

        if ($size === false || $size === 0 || $size > self::MAX_BYTES) {
            return null;
        }

        $json = @file_get_contents($file, false, null, 0, self::MAX_BYTES + 1);

        return is_string($json) && strlen($json) <= self::MAX_BYTES ? self::parse(basename($file, '.json'), $json) : null;
    }

    /**
     * The authority of a file, null when it is not valid.
     *
     * @return array{id: string, name: string, directoryUrl: string, externalAccountBinding: string, test: bool, websiteUrl: string|null, isDefault: bool}|null
     */
    public static function parse(string $id, string $json): ?array
    {
        $data = json_decode($json, true, 4);

        if (preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $id) !== 1 || $id === 'custom' || ! is_array($data)) {
            return null;
        }

        $name = $data['name'] ?? null;
        $test = $data['test'] ?? false;
        $website = $data['website'] ?? null;

        if (! is_string($name) || trim($name) === '' || strlen($name) > 64 || preg_match('/[\x00-\x1f\x7f]/', $name) === 1
            || ! self::isHttps($data['directory'] ?? null) || ! in_array($data['eab'] ?? null, self::EAB, true) || ! is_bool($test)
            || ($website !== null && ! self::isHttps($website)) || array_diff(array_keys($data), self::MEMBERS) !== []) {
            return null;
        }

        return [
            'id' => $id,
            'name' => trim($name),
            'directoryUrl' => $data['directory'],
            'externalAccountBinding' => $data['eab'],
            'test' => $test,
            'websiteUrl' => $website,
            'isDefault' => $id === self::DEFAULT,
        ];
    }

    private static function isHttps(mixed $url): bool
    {
        return is_string($url) && filter_var($url, FILTER_VALIDATE_URL) !== false && str_starts_with($url, 'https://')
            && preg_match('/[\s"\'`\\\\<>]/', $url) !== 1;
    }

    /** The directory of the provider files, null when mailcow's `data/web/inc` is not mounted or has none. */
    private static function directory(): ?string
    {
        $dir = trim((string) config('restv2.mailcow_inc_dir'));

        if ($dir === '') {
            return null;
        }

        $dir = (str_starts_with($dir, '/') ? rtrim($dir, '/') : base_path(rtrim($dir, '/'))).'/'.self::DIRECTORY;

        return is_dir($dir) ? $dir : null;
    }
}
