<?php
declare(strict_types=1);

use App\Consts\Plugin as PluginConfig;
use App\Util\Opcache;
use Kernel\Annotation\Plugin as Lifecycle;
use Kernel\Exception\JSONException;
use Kernel\Plugin\Hook;
use Kernel\Util\Plugin;

function _plugin_start(string $name, bool $check = false): void
{
    // The settings controller also calls this for storefront themes.
    if ($check && Hook::inst()->directory($name) === null) {
        return;
    }
    _plugin_change_status($name, 1, $check);
}

function _plugin_stop(string $name): void
{
    _plugin_change_status($name, 0);
}

function _plugin_change_status(string $name, int $status, bool $check = false): void
{
    $hooks = Hook::inst();
    $path = $hooks->directory($name);
    if ($path === null) {
        throw new JSONException('本机插件不存在或目录无效');
    }

    $lockFile = $path . '/Config/.lifecycle.lock';
    if (is_link($lockFile) || ($lock = @fopen($lockFile, 'c')) === false) {
        throw new JSONException('无法打开插件启停锁');
    }
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            throw new JSONException('插件正在启停，请重试');
        }

        $file = $path . '/Config/Config.php';
        Opcache::invalidate($file);
        $config = $hooks->configuration($path);
        if ((int)($config[PluginConfig::STATUS] ?? 0) === $status) {
            return;
        }

        // Callbacks complete before the new status becomes visible to other requests.
        if ($status === 1) {
            $handlers = $hooks->discover($name, $path);
        }
        if (!$check) {
            $previousPlugin = Plugin::$currentPluginName;
            Plugin::$currentPluginName = $name;
            try {
                $hooks->runState($name, $path, $status === 1 ? Lifecycle::START : Lifecycle::STOP);
            } finally {
                Plugin::$currentPluginName = $previousPlugin;
            }
        }

        // Lifecycle callbacks can update settings. Preserve their changes.
        $config = $hooks->configuration($path);
        $config[PluginConfig::STATUS] = $status;
        _plugin_write_config($file, $config);
        if ($status === 1) {
            $hooks->register($name, $handlers);
        } else {
            $hooks->del($name);
        }
    } finally {
        fclose($lock);
    }
}

function _plugin_write_config(string $file, array $config): void
{
    $directory = dirname($file);
    $temporary = @tempnam($directory, '.config-');
    if ($temporary === false) {
        throw new JSONException('无法创建插件配置文件');
    }
    try {
        if (dirname($temporary) !== $directory) {
            throw new JSONException('插件配置目录不可写');
        }
        // The existing writer serializes PHP values with var_export and invalidates OPcache.
        setConfig($config, $temporary, true);
        $mode = is_file($file) ? fileperms($file) : 0600;
        if ($mode === false || !chmod($temporary, $mode & 0777) || !rename($temporary, $file)) {
            throw new JSONException('无法保存插件配置');
        }
        Opcache::invalidate($file);
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}
