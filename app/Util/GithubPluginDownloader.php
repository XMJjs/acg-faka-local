<?php
declare(strict_types=1);

namespace App\Util;

use Kernel\Exception\JSONException;
use ZipArchive;

final class GithubPluginDownloader
{
    private const MAX_ENTRIES = 20000;
    private const MAX_FILE_BYTES = 16 * 1024 * 1024;
    private const MAX_PLUGIN_BYTES = 64 * 1024 * 1024;

    /** Populate a new or empty destination. Install and update authorization stays with the caller. */
    public static function download(array $item, string $targetDir): void
    {
        $key = $item['key'] ?? null;
        $type = $item['type'] ?? null;
        $path = is_string($key) && is_int($type) ? GithubPluginRegistry::pluginPath($key, $type) : null;
        if ($path === null || ($item['path'] ?? null) !== $path || GithubPluginRegistry::find($key, $type) === null) {
            throw new JSONException('Plugin is not in the configured GitHub registry.');
        }

        $target = rtrim($targetDir, '/');
        self::checkTarget($target);
        $stage = dirname($target) . '/.github-plugin-' . bin2hex(random_bytes(16));
        if (!@mkdir($stage, 0700)) {
            throw new JSONException('Cannot create plugin staging directory.');
        }
        try {
            $archive = $stage . '/source.zip';
            $output = @fopen($archive, 'xb');
            if ($output === false) {
                throw new JSONException('Cannot open plugin archive for writing.');
            }
            try {
                GithubPluginRegistry::writeArchive($output);
            } finally {
                fclose($output);
            }

            $payload = $stage . '/payload';
            if (!@mkdir($payload, 0755)) {
                throw new JSONException('Cannot create plugin payload directory.');
            }
            self::extract($archive, $path, $payload, $type === 2 ? 'Config.php' : 'Config/Info.php');
            self::checkTarget($target);
            // Same-filesystem rename publishes only a complete payload, without merging into old files.
            if (!@rename($payload, $target)) {
                throw new JSONException('Cannot publish staged plugin.');
            }
        } finally {
            self::removeStage($stage);
        }
    }

    private static function checkTarget(string $target): void
    {
        if (!str_starts_with($target, '/') || !GithubPluginRegistry::safePath(substr($target, 1))) {
            throw new JSONException('Invalid plugin destination path.');
        }
        clearstatcache(true);
        for ($parent = dirname($target); $parent !== '/'; $parent = dirname($parent)) {
            if (is_link($parent) || !is_dir($parent)) {
                throw new JSONException('Plugin destination ancestors must be real directories.');
            }
        }
        if (is_link($target) || (file_exists($target) && (!is_dir($target) || @scandir($target) !== ['.', '..']))) {
            throw new JSONException('Plugin destination must be new or an empty, non-symlink directory.');
        }
    }

    public static function extractLocal(string $archive, string $payload, int $type): void
    {
        $size = filesize($archive);
        if ($size === false || $size > self::MAX_PLUGIN_BYTES) {
            throw new JSONException('扩展包超过大小限制');
        }
        self::checkTarget($payload);
        self::extract($archive, null, $payload, $type === 2 ? 'Config.php' : 'Config/Info.php');
    }

    private static function extract(string $archive, ?string $pluginPath, string $payload, string $entryPoint): void
    {
        $zip = new ZipArchive();
        if ($zip->open($archive, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new JSONException('Invalid GitHub plugin ZIP archive.');
        }
        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw new JSONException('GitHub plugin ZIP contains too many entries.');
            }
            $root = null;
            $files = [];
            $seen = [];
            $bytes = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false || !$zip->getExternalAttributesIndex($i, $os, $attributes)) {
                    throw new JSONException('Cannot inspect GitHub plugin ZIP entry.');
                }
                $directory = str_ends_with($stat['name'], '/');
                $name = $directory ? substr($stat['name'], 0, -1) : $stat['name'];
                $mode = ($attributes >> 16) & 0170000;
                if (!GithubPluginRegistry::safePath($name) || ($attributes & 0x408) !== 0
                    || ($mode !== 0 && $mode !== ($directory ? 0040000 : 0100000))) {
                    throw new JSONException('Unsafe path or file type in GitHub plugin ZIP.');
                }
                if (isset($seen[strtolower($name)])) {
                    throw new JSONException('Duplicate path in GitHub plugin ZIP.');
                }
                $seen[strtolower($name)] = true;
                if ($pluginPath === null) {
                    if ($directory) continue;
                    $prefix = '';
                } else {
                $top = explode('/', $name, 2)[0];
                $root ??= $top;
                if ($top !== $root || ($name === $root && !$directory)) {
                    throw new JSONException('Invalid GitHub ZIP root directory.');
                }
                $prefix = $root . '/' . $pluginPath . '/';
                if ($directory || !str_starts_with($name, $prefix)) {
                    continue;
                }
                }
                $size = $stat['size'];
                if ($size < 0 || $size > self::MAX_FILE_BYTES || ($bytes += $size) > self::MAX_PLUGIN_BYTES) {
                    throw new JSONException('GitHub plugin exceeds the extraction size limit.');
                }
                $relative = substr($name, strlen($prefix));
                if ($relative === '.local-catalogue.json') continue;
                $files[$relative] = [$stat['name'], $size];
            }
            if (!isset($files[$entryPoint])) {
                throw new JSONException('GitHub plugin is missing its required entry point.');
            }
            foreach ($files as $relative => [$name, $size]) {
                self::extractFile($zip, $name, $payload . '/' . $relative, $size);
            }
        } finally {
            $zip->close();
        }
    }

    private static function extractFile(ZipArchive $zip, string $name, string $destination, int $size): void
    {
        $parent = dirname($destination);
        if (!is_dir($parent) && !@mkdir($parent, 0755, true)) {
            throw new JSONException('Cannot create staged plugin subdirectory.');
        }
        // All parents are in the private staging tree. Only freshly created regular files are written.
        $input = @$zip->getStream($name);
        if ($input === false) {
            throw new JSONException('Cannot read GitHub plugin ZIP entry.');
        }
        try {
            $output = @fopen($destination, 'xb');
            if ($output === false) {
                throw new JSONException('Cannot create staged plugin file.');
            }
            try {
                if (stream_copy_to_stream($input, $output, $size + 1) !== $size || !fflush($output)) {
                    throw new JSONException('Incomplete or oversized GitHub plugin ZIP entry.');
                }
            } finally {
                fclose($output);
            }
        } finally {
            fclose($input);
        }
    }

    private static function removeStage(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(@scandir($path) ?: [], ['.', '..']) as $child) {
                self::removeStage($path . '/' . $child);
            }
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }
}
