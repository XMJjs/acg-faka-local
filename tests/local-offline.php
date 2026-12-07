<?php
declare(strict_types=1);

// Exercise the local runtime with test files, without booting a database or the web kernel.
define('BASE_PATH', sys_get_temp_dir() . '/acg-offline-' . bin2hex(random_bytes(8)));
require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/kernel/Plugin.php';
function config(string $name): array { return $name === 'app' ? require dirname(__DIR__) . '/config/app.php' : []; }
require dirname(__DIR__) . '/kernel/Helper.php';
function ensure(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function cleanup(string $path): void {
    if (is_dir($path) && !is_link($path)) {
        foreach (array_diff(scandir($path), ['.', '..']) as $name) cleanup($path . '/' . $name);
        rmdir($path);
    } else { unlink($path); }
}

mkdir(BASE_PATH, 0700);
try {
    $app = new App\Service\Bind\App();
    ensure($app->getVersions() === [] && $app->plugins([])['count'] === 0 && $app->ad() === [], 'Offline defaults changed');
    $mcp = new App\Service\Bind\Mcp();
    ensure(count($mcp->tools()) === 7, 'Unexpected MCP tools');
    foreach (['list_plugins', 'create_plugin', 'upload_install_kit', 'submit_update', 'set_price'] as $name) {
        try { $mcp->call($name, []); throw new RuntimeException('Legacy tool available: ' . $name); }
        catch (Kernel\Exception\JSONException $error) { ensure(str_contains($error->getMessage(), $name), 'Unexpected rejection'); }
    }
    $dest = BASE_PATH . '/unpacked';
    mkdir($dest, 0700);
    $zip = new ZipArchive();
    $file = BASE_PATH . '/fixture.zip';
    ensure($zip->open($file, ZipArchive::CREATE) === true, 'Cannot open fixture');
    $zip->addFromString('Config/Info.php', "<?php return ['NAME' => 'Fixture'];\n");
    $zip->close();
    App\Util\GithubPluginDownloader::extractLocal($file, $dest, 0);
    ensure(is_file($dest . '/Config/Info.php'), 'Local archive did not stage');
    $plugin = BASE_PATH . '/app/Plugin/Fixture';
    mkdir($plugin . '/Hook', 0700, true);
    rename($dest . '/Config', $plugin . '/Config');
    file_put_contents($plugin . '/Hook/Example.php', <<<'PHP2'
<?php
namespace App\Plugin\Fixture\Hook;
class Example {
    #[\Kernel\Annotation\Hook(point: 9999)]
    public function report(): string { return 'fixture ran'; }
    #[\Kernel\Annotation\Plugin(state: \Kernel\Annotation\Plugin::START)]
    public function start(): void { $GLOBALS['started'] = true; }
}
PHP2);
    spl_autoload_register(static function (string $class) use ($plugin): void {
        if ($class === 'App\\Plugin\\Fixture\\Hook\\Example') require $plugin . '/Hook/Example.php';
    });
    $hooks = Kernel\Plugin\Hook::inst();
    $hooks->load();
    ensure(!$hooks->isEnabled('Fixture'), 'Unconfigured plugin unexpectedly enabled');
    _plugin_start('Fixture');
    ensure(($GLOBALS['started'] ?? false) && $hooks->isEnabled('Fixture'), 'Start callback did not run');
    $hooks->load();
    ensure($hooks->exist('Fixture', 9999, 'App\\Plugin\\Fixture\\Hook\\Example', 'report'), 'Hook not rediscovered');
    _plugin_stop('Fixture');
    $hooks->load();
    ensure(!$hooks->isEnabled('Fixture'), 'Stop status not persisted');
    echo "PASS: offline defaults, legacy MCP routes, ZIP staging, plugin lifecycle and hook discovery\n";
} finally { cleanup(BASE_PATH); }
