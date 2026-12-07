# 最终版源码审计与测试记录

基线：上游 `lizhipay/acg-faka@f3595f6`（3.8.7）。下面每一条都是对最终包实际执行过的检查；未执行的环节单列在最后。

## 官方接口

| 项 | 结果 |
| --- | --- |
| 对比上游源码定位调用点 | 反向检索 `BASE_APP_SERVER`、`mcycdn`、`acgshe`、`bootkey`、`ACG_HWID`、`_plugin_download`、`_request(`、`__acg_http_download`、`APP_URL`、`_APP_STORE_LOAD_STATE` |
| 上游命中 | 商店常量与内联地址在 `app/Service/App.php`、`kernel/Kernel.php`；`_plugin_download` 调用在 `app/Service/Bind/App.php`；`APP_URL` 拼接在若干后台控制器 |
| 最终包命中 | 上述标识在 `app/`、`kernel/`、`config/`、`assets/`、`docker/` 中均为 0；`getenv()` 只剩数据库连接参数 |
| 加密组件 | 上游专有 `kernel/Plugin.php` 不在包内；包内为可读本地实现（sha256 `a0600e6e162a19a80a359685b1064b86ac2a39b8fa1c330bb59930759b606cda`）。未解密或执行上游原件 |
| 混淆特征扫描 | 沿用上一轮的 PHP/JS 混淆加载器与编码执行特征扫描，最终包无命中 |

上游原件离线解开第一层后确认存在 `POST /v2/store/bootkey` 引导密钥请求（3.6.5 起即有）。该路径随原件一起被排除，不进最终包。

## 第三方非源码资源

| 项 | 处理 |
| --- | --- |
| `hiddeninput.exe` | 移除；Windows 隐藏输入改走明文回退或不支持 |
| HTMLPurifier 三份定义缓存 `.ser` | 移除，运行时可再生 |
| HTMLPurifier `ConfigSchema/schema.ser` | 移除。`ConfigSchema::instance()` 改为从同包 `ConfigSchema/schema/*.txt` 重建；重建结果与原 `.ser` 反序列化结果逐一相等（`SCHEMA_EQUAL`，128 项定义） |
| Google Fonts | 按确认范围保留在线加载 |

| HTMLPurifier `EntityLookup/entities.ser` | 保留。经检查是 UTF-8 纯文本的 PHP 序列化实体名对照表（`a:253:{...}`），无代码，打开即可阅读；属于查表数据，不在本次移除范围。 |

## 已执行测试

- `php -l`：1183 个 PHP 文件全部通过。
- `node --check`：修改涉及的前端脚本通过；`bash -n tests/smoke-install.sh` 通过。
- `php tests/local-offline.php`：离线默认值、旧商店 MCP 工具拒绝、ZIP 暂存、插件启停与 Hook 发现全部通过。
- `python3 tests/release_test.py`：4 项发布包构建/校验/暂存测试通过。
- `App\Util\RichHtml::sanitize()`：在删除 `.ser` 后正常净化，脚本标签被剥离。
- 归档完整性：`unzip -t` 通过。

## 未验证

- 真实数据库全新安装与旧库迁移（本机 MariaDB 初始化崩溃、Oracle MySQL 无法在 iSH 加载）未执行；仓库内的 CI 安装测试尚未在 Actions 上跑通。
- 已安装站点的服务端与浏览器整站抓包未做。第三方面板字体、前端打包产物与后装扩展的许可/行为不在本记录范围内。
