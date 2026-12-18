# SandAdmin

SandAdmin 1.x 是基于 Webman/Workerman 的 PHP 管理后台宿主：后端在 `server/`，前端在 `admin-web/`，插件代码在 `server/plugin/`。

## 4 步安装

> 准备：PHP 8.4+（含 pdo_pgsql 或 pdo_mysql）、Composer、PostgreSQL 15+（推荐）或 MySQL 8.4 LTS+。从源码拉取时还需要 Node.js 24+ 与 pnpm；发行包已带 `admin-web/dist` 时可跳过前端构建。

**1. 拉代码并装依赖**（拿到 zip 就解压后进入目录）

```bash
git clone https://github.com/supdger/sandadmin.git
cd sandadmin
cd server && composer install --no-dev --optimize-autoloader
cd ../admin-web && pnpm install --frozen-lockfile && pnpm build
```

**2. 填 `server/.env`**

```bash
cd ../server
cp .env.example .env
```

只改必需项：`DB_HOST`、`DB_PORT`、`DB_NAME`、`DB_USER`、`DB_PASSWORD`、`SANDADMIN_SERVER_PORT=8791`、`SAND_SITE_ORIGIN=http://127.0.0.1:8791`。用域名或 HTTPS 部署时，把站点源改成最终访问地址。

**3. 初始化管理员与迁移**

```bash
export SAND_DB_PASSWORD='换成数据库密码'
export SAND_ADMIN_PASSWORD='换成至少12位管理员密码'
php plugin/sandadmin/bin/sand install --force --confirm=INSTALL \
  --host=127.0.0.1 --port=5432 --database=sandadmin --user=sandadmin \
  --data=pure --base=.
php plugin/sandadmin/bin/sand migrate --base=.
```

不设 `SAND_ADMIN_PASSWORD` 时，安装命令会生成一次初始密码并只打印到当前终端。

**4. 启动并访问**

```bash
php start.php start -d
```

浏览器打开 `http://127.0.0.1:8791`，用第 3 步的管理员账号登录（未改用户名时默认 `admin`）。停止服务：`php start.php stop`；查看状态：`php start.php status`。

## 目录说明

| 路径 | 用途 |
| --- | --- |
| `server/` | 标准 Webman 宿主；`server/plugin/sandadmin/src/` 是 1.x 内核权威源码，`server/app/` 是薄壳 |
| `admin-web/` | 唯一管理端前端，构建产物是 `admin-web/dist` |
| `server/plugin/` | 未发包代码与插件运行目录 |
| `server/vendor/` | 只接发布到 Packagist 并写进 `server/composer.json` 的标准 Webman 组件 |
| `contract/` | OpenAPI 与接口约定 |
| `docs/` | 安装、宝塔/Nginx 部署模板与排错 |
| `catalog.json` | 插件目录元数据 |

## 部署文档

- [极简安装详解](docs/install.md)
- [宝塔 / Nginx 生产部署模板](docs/deploy/README.md)
- [常见报错速查](docs/deploy/troubleshooting.md)
- [部署边界与升级纪律](DEPLOYMENT.md)
- [AI 开发入口](AGENTS.md)

## 来源与许可证

SandAdmin 衍生自 [SaiAdmin 6.x](https://github.com/saithink/saiadmin/tree/6.x)，底层遵循 [Webman 官方规范](https://www.workerman.net/webman) 与 [Webman 插件规范](https://www.workerman.net/plugin/242)。本仓使用 MIT 许可证；上游和第三方组件的版权与许可见 [LICENSE](LICENSE) 和 [NOTICE](NOTICE)。
