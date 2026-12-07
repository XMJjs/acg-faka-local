<?php
declare(strict_types=1);

namespace Kernel\Plugin;

use App\Consts\Plugin as PluginConfig;
use Kernel\Annotation\Hook as HookAnnotation;
use Kernel\Annotation\Plugin as Lifecycle;
use Kernel\Component\Singleton;
use Kernel\Container\Di;
use Kernel\Exception\JSONException;
use Kernel\Util\Plugin;

class Hook
{
    use Singleton;

    private const ROOT = BASE_PATH . '/app/Plugin';

    private array $enabled = [];

    public function load(): void
    {
        $this->enabled = [];
        $names = is_dir(self::ROOT) ? scandir(self::ROOT) : [];
        foreach ($names ?: [] as $name) {
            try {
                $hooks = $this->discoverEnabled($name);
                if ($hooks !== null) {
                    $this->enabled[$name] = $hooks;
                }
            } catch (\Throwable $error) {
                error_log(sprintf('Plugin %s: hook discovery failed (%s in %s:%d)',
                    $name, get_class($error), $error->getFile(), $error->getLine()));
            }
        }
        $this->publish();
    }

    public function isEnabled(string $name): bool
    {
        return isset($this->enabled[$name]);
    }

    public function del(string $name): void
    {
        unset($this->enabled[$name]);
        $this->publish();
    }

    public function add(string $name): void
    {
        $hooks = $this->discoverEnabled($name);
        if ($hooks === null) {
            $this->del($name);
            return;
        }
        $this->register($name, $hooks);
    }

    public function register(string $name, array $hooks): void
    {
        $this->enabled[$name] = $hooks;
        $this->publish();
    }

    public function exist(string $name, int $point, string $namespace, string $method): bool
    {
        foreach ($this->enabled[$name][$point] ?? [] as $hook) {
            if (strcasecmp($hook['namespace'], ltrim($namespace, '\\')) === 0
                && strcasecmp($hook['method'], $method) === 0) {
                return true;
            }
        }
        return false;
    }

    public function directory(string $name): ?string
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{1,100}\z/', $name)) {
            return null;
        }
        $root = realpath(self::ROOT);
        if ($root === false) {
            return null;
        }
        $path = $root . '/' . $name;
        if (realpath($path) !== $path || realpath($path . '/Config') !== $path . '/Config'
            || realpath($path . '/Config/Info.php') !== $path . '/Config/Info.php'
            || !is_file($path . '/Config/Info.php')) {
            return null;
        }
        return $path;
    }

    public function configuration(string $path): array
    {
        $file = $path . '/Config/Config.php';
        clearstatcache(true, $file);
        if (is_link($file)) {
            throw new JSONException('插件配置路径不安全');
        }
        if (!file_exists($file)) {
            return [];
        }
        if (!is_file($file) || !is_array($config = require $file)) {
            throw new JSONException('插件配置文件无效');
        }
        return $config;
    }

    public function runState(string $name, string $path, int $state): void
    {
        foreach ($this->methods($name, $path) as [$class, $method]) {
            if ($this->annotationValue($method, Lifecycle::class, 'state') === $state) {
                $instance = new $class();
                Di::inst()->inject($instance);
                $method->invoke($instance);
            }
        }
    }

    private function discoverEnabled(string $name): ?array
    {
        $path = $this->directory($name);
        if ($path === null || (int)($this->configuration($path)[PluginConfig::STATUS] ?? 0) !== 1) {
            return null;
        }
        return $this->discover($name, $path);
    }

    public function discover(string $name, string $path): array
    {
        $hooks = [];
        foreach ($this->methods($name, $path) as [$class, $method]) {
            $point = $this->annotationValue($method, HookAnnotation::class, 'point');
            if ($point !== null) {
                $hooks[$point][] = [
                    'namespace' => $class,
                    'method' => $method->name,
                    'pluginName' => $name,
                ];
            }
        }
        return $hooks;
    }

    private function methods(string $name, string $path): iterable
    {
        $directory = $path . '/Hook';
        if (!is_dir($directory)) {
            return;
        }
        if (realpath($directory) !== $directory || ($files = scandir($directory)) === false) {
            throw new JSONException('插件钩子目录不可读或路径不安全');
        }
        foreach ($files as $file) {
            if (!preg_match('/\A([A-Za-z_][A-Za-z0-9_]*)\.php\z/', $file, $match)
                || !is_file($directory . '/' . $file)) {
                continue;
            }
            if (realpath($directory . '/' . $file) !== $directory . '/' . $file) {
                throw new JSONException('插件钩子文件路径不安全');
            }
            $class = 'App\\Plugin\\' . $name . '\\Hook\\' . $match[1];
            if (class_exists($class)) {
                $reflection = new \ReflectionClass($class);
                if ($reflection->isInstantiable()) {
                    foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                        yield [$class, $method];
                    }
                }
            }
        }
    }

    private function annotationValue(\ReflectionMethod $method, string $annotation, string $parameter): ?int
    {
        $attribute = $method->getAttributes($annotation)[0] ?? null;
        if ($attribute === null) {
            return null;
        }
        $attribute->newInstance();
        $arguments = $attribute->getArguments();
        return (int)($arguments[$parameter] ?? $arguments[0]);
    }

    private function publish(): void
    {
        ksort($this->enabled, SORT_STRING);
        $hooks = [];
        foreach ($this->enabled as $points) {
            foreach ($points as $point => $handlers) {
                foreach ($handlers as $handler) {
                    $hooks[$point][] = $handler;
                }
            }
        }
        Plugin::$container['hook'] = $hooks;
    }
}
