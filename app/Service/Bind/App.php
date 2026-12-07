<?php
declare(strict_types=1);

namespace App\Service\Bind;

use App\Util\File;
use Kernel\Exception\JSONException;
use Kernel\Util\Plugin;
use Kernel\Util\SQL;

/**
 * Class AppService
 * @package App\Service\Impl
 */
class App implements \App\Service\App
{

    public function getVersions(): array
    {
        $release = \App\Util\LocalRelease::latest();
        return $release === null ? [] : [$release];
    }
    public function installPlugin(string $key, int $type, int $pluginId, ?string $archive = null): void
    {
        $target = self::extensionPath($key, $type);
        if (file_exists($target) || is_link($target)) {
            throw new JSONException('扩展目录已存在，请到本地扩展管理页检查');
        }
        $stage = self::stageExtension($key, $type, $archive);
        try {
            if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0755, true) && !is_dir(dirname($target))) {
                throw new JSONException('无法创建扩展父目录');
            }
            if (file_exists($target) || is_link($target) || !@rename($stage, $target)) {
                throw new JSONException('无法写入扩展目录');
            }
            self::extensionSql($target . '/install.sql');
            if ($type === 0) {
                Plugin::runHookState($key, \Kernel\Annotation\Plugin::INSTALL);
            }
            \Kernel\Util\Lang::scanExtensionPacks();
        } finally {
            if (is_dir($stage)) File::delDirectory($stage);
        }
    }

    public function updatePlugin(string $key, int $type, int $pluginId): void
    {
        $target = self::extensionPath($key, $type);
        if (!is_dir($target) || is_link($target)) {
            throw new JSONException('扩展尚未安装或目录无效');
        }
        $item = \App\Util\GithubPluginRegistry::find($key, $type);
        if ($item === null || !self::canUpdate($key, $type, (string)$item['version'])) {
            throw new JSONException('只可更新从当前 GitHub 目录安装且有新版的扩展');
        }
        $stage = self::stageExtension($key, $type);
        $previous = dirname($stage) . '/backup-' . bin2hex(random_bytes(12));
        $wasRunning = $type === 0 && (int)(Plugin::getPlugin($key, false)[\App\Consts\Plugin::PLUGIN_CONFIG]['STATUS'] ?? 0) === 1;
        $stopped = $moved = $deployed = false;
        try {
            if ($wasRunning) {
                \_plugin_stop($key);
                $stopped = true;
            }
            if ($type !== 2 && is_file($target . '/Config/Config.php')) {
                if (!is_dir($stage . '/Config') || !copy($target . '/Config/Config.php', $stage . '/Config/Config.php')) {
                    throw new JSONException('无法保留扩展的现有配置');
                }
            }
            if (!@rename($target, $previous)) {
                throw new JSONException('无法备份现有扩展目录');
            }
            $moved = true;
            if (!@rename($stage, $target)) {
                throw new JSONException('无法写入新版扩展目录');
            }
            $deployed = true;
            self::extensionSql($target . '/update.sql');
            if ($type === 0) {
                Plugin::runHookState($key, \Kernel\Annotation\Plugin::UPGRADE);
            } elseif ($type === 2 && is_dir(BASE_PATH . '/runtime/view')) {
                File::delDirectory(BASE_PATH . '/runtime/view');
            }
            \Kernel\Util\Lang::scanExtensionPacks();
        } catch (\Throwable $e) {
            if ($deployed) @rename($target, $stage);
            if ($moved && !@rename($previous, $target)) {
                throw new JSONException('目录恢复失败；备份位于 runtime/plugin/' . basename($previous), 0, $e);
            }
            if ($stopped) {
                try { \_plugin_start($key); } catch (\Throwable) {}
            }
            throw $e;
        } finally {
            if (is_dir($stage)) File::delDirectory($stage);
        }
        if ($wasRunning) \_plugin_start($key);
        // 扩展可能有自有数据，保留整目录备份以便管理员恢复。
    }

    public function uninstallPlugin(string $key, int $type): void
    {
        $path = self::extensionPath($key, $type);
        if (is_link($path)) throw new JSONException('扩展目录不能是符号链接');
        if (is_dir($path)) File::delDirectory($path);
        \Kernel\Util\Lang::forgetExtension($key);
    }

    public static function extensionPath(string $key, int $type): string
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{1,100}\z/', $key)) {
            throw new JSONException('非法的扩展标识');
        }
        return BASE_PATH . match ($type) {
            0 => '/app/Plugin/',
            1 => '/app/Pay/',
            2 => '/app/View/User/Theme/',
            default => throw new JSONException('非法的扩展类型'),
        } . $key;
    }

    public static function canUpdate(string $key, int $type, string $version): bool
    {
        $repo = \App\Util\GithubPluginRegistry::repo();
        $marker = self::extensionPath($key, $type) . '/.local-catalogue.json';
        if ($repo === null || !is_file($marker) || is_link($marker) || filesize($marker) > 2048) return false;
        $record = json_decode((string)file_get_contents($marker), true);
        return ($record['repo'] ?? null) === $repo && is_string($record['version'] ?? null)
            && version_compare($version, $record['version'], '>');
    }

    private static function stageExtension(string $key, int $type, ?string $archive = null): string
    {
        $item = $archive === null ? \App\Util\GithubPluginRegistry::find($key, $type) : null;
        if ($archive === null && $item === null) throw new JSONException('配置的 GitHub 插件目录中未找到扩展');
        $stage = BASE_PATH . '/runtime/plugin/staging-' . bin2hex(random_bytes(12));
        if (!mkdir($stage, 0700, true)) throw new JSONException('无法创建扩展暂存目录');
        try {
            $physical = realpath($stage);
            if ($physical === false || is_link($stage)) throw new JSONException('无法解析扩展暂存目录');
            if ($archive !== null) {
                \App\Util\GithubPluginDownloader::extractLocal($archive, $physical, $type);
            } else {
                \App\Util\GithubPluginDownloader::download($item, $physical);
                $marker = json_encode(['repo' => \App\Util\GithubPluginRegistry::repo(), 'version' => $item['version']], JSON_THROW_ON_ERROR);
                if (file_put_contents($stage . '/.local-catalogue.json', $marker) === false) throw new JSONException('无法记录扩展来源');
            }
            $entry = $type === 2 ? '/Config.php' : '/Config/Info.php';
            if (!is_file($stage . $entry)) throw new JSONException('扩展包缺少入口文件');
            if (!chmod($stage, 0755)) throw new JSONException('无法设置扩展目录权限');
            return $stage;
        } catch (\Throwable $e) {
            File::delDirectory($stage);
            throw $e;
        }
    }

    private static function extensionSql(string $file): void
    {
        if (!is_file($file)) return;
        $db = config('database');
        SQL::import($file, $db['host'], $db['database'], $db['username'], $db['password'], $db['prefix'], isset($db['port']) ? (int)$db['port'] : null);
    }
    /**
     * 本地化：插件全部免费，无购买记录。
     */
    public function purchaseRecords(int $pluginId): array
    {
        return ["list" => []];
    }

    /**
     * 本地化：应用商店账号体系已停用。
     */
    public function unbind(int $authId): array
    {
        throw new JSONException("应用商店账号体系已停用");
    }

    /**
     * 本地化：没有授权体系，无需迁移授权。
     */
    public function rebindPlan(): array
    {
        return ["level" => null, "plugins" => []];
    }
    /**
     * 本地化：旧的商店增量升级入口已废弃。
     * 主程序升级请使用 updateFromZip()（GitHub release zip 或管理员手动上传整包）。
     *
     * @throws JSONException
     */
    public function update(): void
    {
        throw new JSONException("请备份站点后手动部署已验证的本地化发布包");
    }
    /**
     * 本地化：不再从官方拉取后台广告/公告，固定返回空列表。
     */
    public function ad(): array
    {
        return [];
    }

    /**
     * 本地化：不再上报「新站点已安装」事件。
     */
    public function install(): void
    {
        // 已脱离异次元应用商店，本地上报已删除
    }
    /**
     * 本地化：应用商店账号体系已移除。
     */
    public function captcha(string $type): array
    {
        throw new JSONException("应用商店账号体系已停用");
    }

    public function register(string $username, string $password, string $captcha, array $cookie): array
    {
        throw new JSONException("应用商店账号体系已停用");
    }

    public function login(string $username, string $password): array
    {
        throw new JSONException("应用商店账号体系已停用");
    }

    /**
     * 本地化：插件列表改由 Controller 直接读取 GitHub 插件仓库
     * （见 App\Util\GithubPluginRegistry）。$pluginId 参数保留仅为兼容旧调用。
     */
    public function plugins(array $data): array
    {
        $registry = \App\Util\GithubPluginRegistry::fetch();
        $group = (int)($data['group'] ?? -1);
        $query = $data['search'] ?? $data['keywords'] ?? '';
        $query = is_string($query) ? trim($query) : '';
        $owner = $data['author_id'] ?? $data['owner'] ?? '';
        $owner = is_scalar($owner) ? trim((string)$owner) : '';
        $rows = [];
        foreach ($registry['items'] as $index => $item) {
            $author = $item['author'];
            $authorId = \App\Util\GithubPluginRegistry::authorId($author);
            if (($group !== -1 && $item['type'] !== $group)
                || (!in_array($owner, ['', '0', '-1'], true) && $owner !== (string)$authorId && $owner !== $author)
                || ($query !== '' && mb_stripos(implode("\n", [$item['name'], $item['key'], $item['description'], $author]), $query, 0, 'UTF-8') === false)) {
                continue;
            }
            $site = $item['web_site'];
            if (!filter_var($site, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($site, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                $site = '';
            }
            $rows[] = [
                'id' => $index + 1,
                'plugin_key' => $item['key'],
                'plugin_name' => $item['name'] ?: $item['key'],
                'type' => $item['type'],
                'version' => $item['version'],
                'description' => $item['description'],
                'update_content' => $item['description'],
                'icon' => \App\Util\GithubPluginRegistry::iconUrl($item['icon']),
                'web_site' => $site,
                'author' => $author,
                'author_id' => $authorId,
                'user' => ['id' => $authorId, 'username' => $author, 'official' => 0],
                'price' => 0,
                'free' => 1,
                'group' => 0,
            ];
        }
        $count = count($rows);
        $page = max(1, (int)($data['page'] ?? 1));
        $limit = (int)($data['limit'] ?? 50);
        $limit = $limit > 0 ? min(100, $limit) : 50;
        $rows = $page - 1 > intdiv($count, $limit) ? [] : array_slice($rows, ($page - 1) * $limit, $limit);
        return [
            'rows' => $rows, 'count' => $count, 'list' => $rows,
            'user' => ['id' => 0, 'username' => '', 'level' => 0], 'purchase' => [],
        ];
    }

    public function authors(): array
    {
        $authors = [];
        foreach (\App\Util\GithubPluginRegistry::fetch()['items'] as $item) {
            $name = $item['author'];
            if ($name !== '') {
                $authors[$name] = ['id' => \App\Util\GithubPluginRegistry::authorId($name), 'username' => $name];
            }
        }
        ksort($authors, SORT_STRING);
        return array_values($authors);
    }

    public function developerPlugins(array $data): array
    {
        throw new JSONException("开发者中心已停用，插件请通过 GitHub 仓库分发");
    }

    public function developerCreatePlugin(array $data): array
    {
        throw new JSONException("开发者中心已停用，插件请通过 GitHub 仓库分发");
    }

    /**
     * 本地化：插件一律免费，无购买流程。
     */
    public function purchase(int $type, int $pluginId, int $payType): array
    {
        throw new JSONException("本地版插件免费，无需购买");
    }

    public function developerCreateKit(array $data): array
    {
        throw new JSONException("开发者中心已停用，插件请通过 GitHub 仓库分发");
    }

    public function developerDeletePlugin(array $data): array
    {
        throw new JSONException("开发者中心已停用，插件请通过 GitHub 仓库分发");
    }

    /**
     * 本地化：不再把插件安装包上传到官方接口审核。
     */
    public function upload(array $data): array
    {
        throw new JSONException("本地版不再向官方上传插件安装包");
    }

    public function developerUpdatePlugin(array $data): array
    {
        throw new JSONException("开发者中心已停用，插件请通过 GitHub 仓库分发");
    }

    public function developerPluginPriceSet(array $data): array
    {
        throw new JSONException("开发者中心已停用，插件请通过 GitHub 仓库分发");
    }

    public function bindLevel(int $authId): array
    {
        throw new JSONException("应用商店授权体系已停用");
    }

    public function levels(): array
    {
        return ["list" => []];
    }

    public function service(): array
    {
        // 本地版始终视为「最高可用等级」，前端不再提示购买/升级授权
        return ["level" => null, "is_have_level" => false, "local" => true];
    }

    public function editPassword(array $data): array
    {
        throw new JSONException("应用商店账号体系已停用");
    }

}
