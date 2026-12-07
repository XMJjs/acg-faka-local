# 直接部署（无需 composer install）

仓库已随包提交运行依赖 `vendor/`，克隆即可运行。站点凭据、安装锁和运行时数据不在仓库里，由安装向导生成。

## 方式一：Docker（推荐）

```bash
git clone https://github.com/XMJjs/acg-faka-local.git
cd acg-faka-local
docker compose up -d --build
```

容器自带 MariaDB 与 Redis，数据都在 `/data` 卷里。打开 `http://服务器IP`，按向导完成安装。

## 方式二：手动部署

| 项目 | 要求 |
| --- | --- |
| PHP | 8.0 及以上，推荐 8.3（`vendor` 的 autoload 按 Linux/PHP 8.3 生成） |
| 数据库 | MySQL 5.7.8+（或 MariaDB 10.2.7+） |
| PHP 扩展 | `bcmath` `curl` `gd` `mbstring` `pdo` `pdo_mysql` `zip` `openssl` `json` `session`；使用 Redis 会话时另需 `redis` |
| 伪静态 | 必须配置：仓库内已带 `.htaccess`，Nginx 规则见 `README.md` |

1. 克隆到站点目录，Web 根目录指向仓库根，只放行 `index.php` 一个入口。
2. 确认 `config`、`runtime`、`kernel/Install`、`assets/cache` 可写（`chown -R www-data:www-data` 对应目录）。
3. 打开站点首页，填写数据库信息并创建管理员，完成后会自动生成 `config/database.php` 与 `kernel/Install/Lock`。
4. 后台地址：`https://你的域名/admin`。

## 本地检查

```bash
php tests/local-offline.php
```

不连数据库也能跑，用来确认离线默认值、插件启停与 Hook 正常。

## 从旧站升级

旧站数据库需要先按[迁移说明](migrations/README.md)在副本上迁移并核实，再切换代码。不要直接覆盖旧库，也不要向旧库导入 `Install.sql`（它是全新安装用的，含删除表语句）。外联范围见[审计说明](NETWORK-AUDIT.md)。
