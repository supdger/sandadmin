# SandAdmin

SandAdmin 1.x 是基于 Webman/Workerman 的 PHP 管理后台宿主：后端统一在 `server/`，前端统一在 `admin-web/`，插件代码在 `server/plugin/`，默认端口 `8791`。

## 最快跑起来

> 准备：PHP 8.4+（含 pdo_pgsql 或 pdo_mysql）、Composer、Node.js 24+、pnpm、PostgreSQL 15+（推荐）或 MySQL 8.4 LTS+，以及一个空数据库。

三条命令启动：

```bash
git clone https://github.com/supdger/sandadmin.git && cd sandadmin
cd server && composer install --no-dev --optimize-autoloader && cd ../admin-web && pnpm install --frozen-lockfile && pnpm build
cd ../server && php start.php start -d
```

浏览器打开 `http://127.0.0.1:8791`，会自动进入安装向导。第一次启动时终端会显示一串一次性安装令牌，粘贴到安装页；随后按页面填数据库、后台访问地址和第一个管理员。向导会自动生成密钥、写入精简 `server/.env`、建表并创建管理员：不用手工复制 `.env.example`，也不用自己生成密钥。

安装完成后用刚创建的管理员登录。停止服务：`php start.php stop`；查看状态：`php start.php status`。更细的图文步骤见 [3 分钟快速开始](docs/quickstart.md)。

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
| `admin-web/` | 唯一管理端前端，构建产物是 `admin-web/dist` |
| `server/plugin/` | 未发包代码与插件运行目录 |
| `server/vendor/` | 只接发布到 Packagist 并写进 `server/composer.json` 的标准 Webman 组件 |
| `contract/` | OpenAPI 与接口约定 |
| `docs/` | 安装、宝塔/Nginx 部署模板与排错 |
| `catalog.json` | 插件目录元数据 |

## 文档

- [3 分钟快速开始](docs/quickstart.md)
- [安装详解](docs/install.md)
- [宝塔 / Nginx 生产部署模板](docs/deploy/README.md)
- [常见报错速查](docs/deploy/troubleshooting.md)
- [部署边界与升级纪律](DEPLOYMENT.md)
- [AI 开发入口](AGENTS.md)

## 来源与许可证

SandAdmin 衍生自 [SaiAdmin 6.x](https://github.com/saithink/saiadmin/tree/6.x)，底层遵循 [Webman 官方规范](https://www.workerman.net/webman) 与 [Webman 插件规范](https://www.workerman.net/plugin/242)。本仓使用 MIT 许可证；上游和第三方组件的版权与许可见 [LICENSE](LICENSE) 和 [NOTICE](NOTICE)。
