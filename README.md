# SandAdmin

SandAdmin 1.x 是基于 Webman/Workerman 的 PHP 管理后台宿主：后端统一在 `server/`，前端统一在 `admin-web/`，插件代码在 `server/plugin/`，默认端口 `8791`。

## 最快跑起来

> 准备：PHP 8.4+（含 pdo_pgsql 或 pdo_mysql）、Composer、PostgreSQL 15+（推荐）或 MySQL 8.4 LTS+、一个空数据库。源码安装还需要 Node.js 24+ 与 pnpm；发行包已带 `server/public/index.html` 时跳过前端构建。

**1. 拿代码并装依赖**（发行 zip 解压后进入目录即可）

```bash
git clone https://github.com/supdger/sandadmin.git
cd sandadmin
cd server && composer install --no-dev --optimize-autoloader
cd ../admin-web && pnpm install --frozen-lockfile && pnpm build
```

**2. 先启动后端**

```bash
cd ../server
php start.php start -d
```

**3. 打开网页安装向导**

浏览器打开 `http://127.0.0.1:8791/install`，按页面提示填数据库、站点地址和初始管理员。`pnpm build` 已把前端产物并入 `server/public`，后端 8791 会直接托管页面、SPA 路由和 `/api/`，不需要再手工复制文件，也不需要先配 Nginx。向导会自动生成密钥、写入精简 `server/.env`、执行迁移并创建管理员；不需要手工复制 `.env.example`，也不需要手搓密钥。

**4. 登录使用**

安装完成后打开 `http://127.0.0.1:8791`，用刚创建的管理员登录。停止服务：`php start.php stop`；查看状态：`php start.php status`。

## 自动化安装（备选）

命令行只作脚本化和自动化备选，不是给人的首选路径：

```bash
cd server
php webman sand:doctor
php webman sand:install --help
```

按 `--help` 传数据库参数；密码不放命令行，使用 `SAND_INSTALL_DB_PASSWORD` / `SAND_INSTALL_ADMIN_PASSWORD`。安装器同样会自动生成密钥并写精简 `.env`。

## 配置口径

`.env` 只放环境差异项：数据库/Redis、站点地址、端口、实例数、外部服务地址、TLS 路径和密钥。固定框架配置与业务默认值放 `config/`；密钥由安装器生成。真实 `.env` 不要提交、截图或贴进日志。

## 目录说明

| 路径 | 用途 |
| --- | --- |
| `server/` | 标准 Webman 宿主；`server/plugin/sandadmin/src/` 是 1.x 内核权威源码，`server/app/` 是薄壳 |
| `admin-web/` | 唯一管理端前端；先构建到 `admin-web/dist`，`pnpm build` 自动并入 `server/public` |
| `server/plugin/` | 未发包代码与插件运行目录 |
| `server/vendor/` | 只接发布到 Packagist 并写进 `server/composer.json` 的标准 Webman 组件 |
| `contract/` | OpenAPI 与接口约定 |
| `docs/` | 安装、宝塔/Nginx 部署模板与排错 |
| `catalog.json` | 插件目录元数据 |

## 文档

- [安装详解](docs/install.md)
- [宝塔 / Nginx 生产部署模板](docs/deploy/README.md)
- [常见报错速查](docs/deploy/troubleshooting.md)
- [部署边界与升级纪律](DEPLOYMENT.md)
- [AI 开发入口](AGENTS.md)

## 来源与许可证

SandAdmin 衍生自 [SaiAdmin 6.x](https://github.com/saithink/saiadmin/tree/6.x)，底层遵循 [Webman 官方规范](https://www.workerman.net/webman) 与 [Webman 插件规范](https://www.workerman.net/plugin/242)。本仓使用 MIT 许可证；上游和第三方组件的版权与许可见 [LICENSE](LICENSE) 和 [NOTICE](NOTICE)。
