<?php
declare(strict_types=1);

namespace App\Controller\Admin\Api;

use App\Interceptor\ManageSession;
use App\Interceptor\Owner;
use App\Interceptor\Waf;
use App\Model\ManageLog;
use App\Util\Opcache;
use App\Util\PayConfig;
use App\Util\PluginPacker;
use App\Util\Theme;
use Kernel\Annotation\Inject;
use Kernel\Annotation\Interceptor;
use Kernel\Exception\JSONException;

#[Interceptor([Waf::class, ManageSession::class, Owner::class], Interceptor::TYPE_API)]
class App extends Manage
{
    #[Inject]
    private \App\Service\App $app;

    /**
     * @return array
     */
    public function versions(): array
    {
        return $this->json(200, "ok", $this->app->getVersions());
    }

    /**
     * @return array
     */
    public function latest(): array
    {
        $versions = $this->app->getVersions();
        $local = (string)config('app')['version'];
        $release = $versions[0] ?? null;
        $hasUpdate = $release !== null && version_compare($release['version'], $local, '>');
        return $this->json(200, 'ok', [
            'local' => $local,
            'configured' => $release !== null,
            'latest' => !$hasUpdate,
            'version' => $release['version'] ?? $local,
            'url' => $release['url'] ?? null,
        ]);
    }

    /**
     * @return array
     */
    public function update(): array
    {
        $this->app->update();
        return $this->json(200, "升级完成");
    }

    /**
     * @return array
     */
    public function ad(): array
    {
        return $this->json(200, "ok", $this->app->ad());
    }


    public function plugins(): array
    {
        $result = $this->app->plugins($_POST);
        foreach ($result['rows'] as &$item) {
            $key = $item['plugin_key'];
            $type = (int)$item['type'];
            $item['install'] = is_dir(\App\Service\Bind\App::extensionPath($key, $type)) ? 1 : 0;
            $item['can_upgrade'] = $item['install'] === 1 && \App\Service\Bind\App::canUpdate($key, $type, $item['version']);
        }
        unset($item);
        return $this->json(200, 'ok', ['list' => $result['rows'], 'total' => $result['count']]);
    }

    public function authors(): array
    {
        return $this->json(200, 'ok', array_map(static fn(array $author): array => [
            'id' => $author['id'], 'name' => $author['username'],
        ], $this->app->authors()));
    }

    public function install(): array
    {
        $this->app->installPlugin((string)($_POST['plugin_key'] ?? ''), (int)($_POST['type'] ?? -1), (int)($_POST['plugin_id'] ?? 0));
        return $this->json(200, '安装完成');
    }

    public function localInstall(): array
    {
        $file = $_FILES['file'] ?? [];
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
            || !is_uploaded_file($file['tmp_name'])) {
            throw new JSONException('请选择有效的 ZIP 扩展包');
        }
        $this->app->installPlugin((string)($_POST['plugin_key'] ?? ''), (int)($_POST['type'] ?? -1), 0, $file['tmp_name']);
        return $this->json(200, '安装完成');
    }

    public function upgrade(): array
    {
        $this->app->updatePlugin((string)($_POST['plugin_key'] ?? ''), (int)($_POST['type'] ?? -1), (int)($_POST['plugin_id'] ?? 0));
        return $this->json(200, '更新完成');
    }

    public function getUpdates(): array
    {
        return $this->json(200, 'ok', []);
    }

    public function delUpdates(): array
    {
        return $this->json(200, 'ok');
    }
    public function uninstall(): array
    {
        //卸载插件
        $pluginKey = (string)$_POST['plugin_key'];
        $type = (int)$_POST['type'];

        //正在使用的网站模板不能卸载：uninstallPlugin 是直接删目录，
        //删掉当前启用的模板会让前台立刻白屏，且无法从后台恢复
        if ($type == 2) {
            $inUse = [
                'user_theme' => 'PC模板',
                'user_mobile_theme' => '手机模板',
                'user_center_theme' => 'PC会员中心',
                'user_center_mobile_theme' => '手机会员中心',
            ];
            foreach ($inUse as $configKey => $label) {
                if ((string)\App\Model\Config::get($configKey) === $pluginKey) {
                    throw new JSONException("该模板正被「{$label}」使用，请先切换到其它模板再卸载");
                }
            }
        }

        if ($type == 0) {
            _plugin_stop($pluginKey);
        }

        $this->app->uninstallPlugin($pluginKey, $type);

        ManageLog::log($this->getManage(), "卸载了应用({$pluginKey})");
        return $this->json(200, "卸载完成");
    }
}
