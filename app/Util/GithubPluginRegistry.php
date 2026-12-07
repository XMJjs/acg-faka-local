<?php
declare(strict_types=1);

namespace App\Util;

use Kernel\Exception\JSONException;

final class GithubPluginRegistry
{
    private const GROUPS = ['plugins', 'pays', 'themes'];
    private const INDEX_LIMIT = 1024 * 1024;
    private const ARCHIVE_LIMIT = 32 * 1024 * 1024;
    private static array $snapshots = [];

    /** Null means the GitHub marketplace is disabled. */
    public static function repo(): ?array
    {
        $app = config('app');
        $owner = trim((string)($app['github_plugin_owner'] ?? ''));
        $repo = trim((string)($app['github_plugin_repo'] ?? ''));
        $branch = trim((string)($app['github_plugin_branch'] ?? 'main')) ?: 'main';
        if ($owner === '' || $repo === '') {
            return null;
        }
        if (!preg_match('/\A[A-Za-z0-9](?:[A-Za-z0-9-]{0,37}[A-Za-z0-9])?\z/', $owner)
            || !preg_match('/\A[A-Za-z0-9_.-]{1,100}\z/', $repo) || in_array($repo, ['.', '..'], true)
            || strlen($branch) > 255 || !preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.\/-]*\z/', $branch)
            || !self::safePath($branch)) {
            throw new JSONException('Invalid GitHub plugin repository configuration.');
        }
        return compact('owner', 'repo', 'branch');
    }

    public static function fetch(bool $force = false): array
    {
        $repo = self::repo();
        if ($repo === null) {
            return ['schema_version' => 1, 'updated_at' => '', 'items' => [], 'commit' => ''];
        }
        $slug = $repo['owner'] . '/' . $repo['repo'];
        $cacheKey = $slug . '/' . $repo['branch'];
        if (!$force && isset(self::$snapshots[$cacheKey])) {
            return self::$snapshots[$cacheKey];
        }
        // Anonymous requests and no redirects: private and moved repositories fail closed.
        $branchUrl = 'https://api.github.com/repos/' . $slug . '/branches/' . rawurlencode($repo['branch']);
        $branch = self::json($branchUrl);
        $commit = $branch['commit']['sha'] ?? null;
        if (!is_string($commit) || !preg_match('/\A[0-9a-f]{40}\z/', $commit)) {
            throw new JSONException('Invalid GitHub plugin branch response.');
        }
        $index = self::json('https://raw.githubusercontent.com/' . $slug . '/' . $commit . '/plugins.json');
        return self::$snapshots[$cacheKey] = self::normalize($index, $commit);
    }

    public static function find(string $key, int $type): ?array
    {
        if (self::pluginPath($key, $type) === null) {
            return null;
        }
        foreach (self::fetch()['items'] as $item) {
            if ($item['key'] === $key && $item['type'] === $type) {
                return $item;
            }
        }
        return null;
    }

    public static function pluginPath(string $key, int $type): ?string
    {
        return isset(self::GROUPS[$type]) && preg_match('/\A[A-Za-z0-9_-]{1,100}\z/', $key)
            ? self::GROUPS[$type] . '/' . $key : null;
    }

    /** Stable positive ID for the legacy numeric author filter. */
    public static function authorId(string $author): int
    {
        return $author === '' ? 0 : 1 + (int)hexdec(substr(hash('sha256', $author), 0, 7));
    }

    public static function iconUrl(string $icon): string
    {
        if (!self::safePath($icon) || !preg_match('/\.(?:png|jpe?g|gif|webp|ico|svg)\z/i', $icon)) {
            return '/favicon.ico';
        }
        $repo = self::repo();
        if ($repo === null) {
            return '/favicon.ico';
        }
        return 'https://raw.githubusercontent.com/' . $repo['owner'] . '/' . $repo['repo'] . '/'
            . self::fetch()['commit'] . '/' . implode('/', array_map('rawurlencode', explode('/', $icon)));
    }

    public static function clearCache(): void
    {
        self::$snapshots = [];
    }

    /** @param resource $output */
    public static function writeArchive($output): void
    {
        $repo = self::repo();
        if ($repo === null) {
            throw new JSONException('GitHub plugin repository is not configured.');
        }
        self::transfer('https://codeload.github.com/' . $repo['owner'] . '/' . $repo['repo']
            . '/zip/' . self::fetch()['commit'], $output, self::ARCHIVE_LIMIT, 45);
    }

    public static function safePath(string $path): bool
    {
        if ($path === '' || strlen($path) > 1024 || preg_match('/[\x00-\x1f\x7f:%\\\\<>"|?*]/', $path)) {
            return false;
        }
        foreach (explode('/', $path) as $part) {
            if ($part === '' || strlen($part) > 255 || rtrim($part, '. ') !== $part
                || strcasecmp($part, '.git') === 0
                || preg_match('/\A(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|\z)/i', $part)) {
                return false;
            }
        }
        return true;
    }

    private static function normalize(array $index, string $commit): array
    {
        if (($index['schema_version'] ?? null) !== 1 || !is_array($index['items'] ?? null)) {
            throw new JSONException('Invalid plugins.json schema.');
        }
        $items = [];
        foreach ($index['items'] as $item) {
            if (!is_array($item) || !is_string($item['key'] ?? null) || !is_int($item['type'] ?? null)) {
                continue;
            }
            $path = self::pluginPath($item['key'], $item['type']);
            if ($path === null || $path !== ($item['path'] ?? null)) {
                continue;
            }
            $identity = strtolower($path);
            if (isset($items[$identity])) {
                throw new JSONException('Duplicate plugin in plugins.json.');
            }
            $row = ['key' => $item['key'], 'type' => $item['type'], 'path' => $path];
            foreach (['name', 'version', 'author', 'description', 'icon', 'web_site', 'min_app_version'] as $field) {
                $row[$field] = is_string($item[$field] ?? null) ? trim($item[$field]) : '';
            }
            $items[$identity] = $row;
        }
        return [
            'schema_version' => 1,
            'updated_at' => is_string($index['updated_at'] ?? null) ? $index['updated_at'] : '',
            'items' => array_values($items),
            'commit' => $commit,
        ];
    }

    private static function json(string $url): array
    {
        $stream = fopen('php://memory', 'w+b');
        try {
            self::transfer($url, $stream, self::INDEX_LIMIT, 15);
            rewind($stream);
            $result = json_decode(stream_get_contents($stream), true, 32);
            if (!is_array($result)) {
                throw new JSONException('Invalid GitHub plugin metadata.');
            }
            return $result;
        } finally {
            fclose($stream);
        }
    }

    /** URLs are constructed only by this class, never supplied by a caller or the registry. */
    private static function transfer(string $url, $output, int $limit, int $timeout): void
    {
        $received = 0;
        $curl = curl_init($url);
        try {
            curl_setopt_array($curl, [
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HTTPAUTH => CURLAUTH_NONE,
                CURLOPT_NETRC => CURL_NETRC_IGNORED,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_USERAGENT => 'acg-faka-local-plugin-marketplace',
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use ($output, $limit, &$received): int {
                    $received += strlen($chunk);
                    return $received <= $limit ? (int)fwrite($output, $chunk) : 0;
                },
            ]);
            $ok = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            if ($ok === false || $status !== 200) {
                throw new JSONException('GitHub plugin request failed' . ($status ? ' (HTTP ' . $status . ').' : '.'));
            }
        } finally {
            curl_close($curl);
        }
    }
}
