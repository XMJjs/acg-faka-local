# ACG-FAKA 3.8.7 本地化版

基线：`lizhipay/acg-faka@f3595f6ce10759a21e59f07a06563b7589f6fbe6`。本地化方向参考 `NoDoorAction/Acg-Faka-Local@8da37bf`，没有用旧版代码覆盖 3.8.7 的业务模块。

## 安装

在源码根目录执行 `docker compose up -d --build`，然后按安装向导操作。不要使用上游官方镜像代替本地构建。也可按 README 手动部署；只将 `index.php` 作为 PHP Web 入口，不公开 `config`、`kernel`、`runtime`、`vendor`、`scripts`、`migrations` 或 `tests`。PHP CLI 内置服务器只用于隔离测试。

## 网络行为

已移除官方应用商店的安装事件、带域名及客户端 IP 的版本检查、应用商店指纹请求、广告、账号和开发者上传。`config/app.php` 中的 GitHub 仓库默认留空；未配置时，主程序版本检查和扩展目录不会请求 GitHub。

| 功能 | 配置 | 请求时机与目标 |
| --- | --- | --- |
| 主程序版本检查 | `github_owner`、`github_repo` | 管理员点击版本号后访问 `api.github.com`；新版本只显示发布页链接 |
| 扩展目录 | `github_plugin_owner`、`github_plugin_repo`、`github_plugin_branch` | 管理员打开目录后访问 `api.github.com` 和 `raw.githubusercontent.com`；安装、更新时还访问 `codeload.github.com` |
| 本地 ZIP 导入 | 无 | 不请求 GitHub；安装包自身的代码可以发起请求 |

扩展目录兼容 `NoDoorAction/Acg-Faka-Plugins` 的 `plugins.json` 格式。只配置可信仓库；PHP 扩展能以站点进程权限运行，即使压缩包通过文件校验，也不代表扩展业务代码安全。支付、邮件、短信、店铺对接等用户配置的业务外联未禁用；这不是整站出站防火墙。

## 更新与回滚

主程序不在 Web 进程里自动覆盖。保留旧站目录，先备份数据库和持久化文件，在另一目录和独立恢复库中验证新版本，再切换。不要向旧库重新导入 `kernel/Install/Install.sql`：它是全新安装用的 schema，包含删除旧表的语句。

从参考版 3.5.7 升级时，参见[数据库迁移说明](migrations/README.md)。`php scripts/migrate.php` 默认只预览；在独立恢复库中核对表结构和支付渠道映射之后，才使用 `--apply`。此迁移尚未通过真实数据库回归，不应直接对生产库执行。

在可信、干净的源码树中，可用 `scripts/build-local-release --output /path/outside-acg/acg.zip` 生成带 `vendor/` 的离线应用包并输出 SHA-256。用 `scripts/stage-local-release --archive /path/outside-acg/acg.zip --sha256 <可信摘要> --destination /path/to/new-site --live-webroot /path/to/old-site` 校验并解到全新目录。它不会切换站点、复制凭据或修改数据库。请保留完整源码包中的迁移和部署工具；这份脚本构建的应用包只包含运行所需的代码。

版本切换前应验证最新商品、订单、库存及用户余额读写，并逐一核对旧插件、支付渠道、主题、回调域名和回调地址。数据库 DDL 不能依赖事务回滚；数据库迁移失败或业务写入已发生时，程序目录回退不能替代备份恢复。

## 本地快速验收

```sh
php tests/local-offline.php
```

此测试检查离线默认值、旧商店 MCP 接口不可用、ZIP 暂存、插件启停和 Hook 发现；不是整站流量审计，也不替代带数据库的安装、迁移和支付回归。
