# SandAdmin

SandAdmin 1.x 是基于 Webman/Workerman 的 PHP 管理后台宿主：后端统一在 `server/`，前端源码统一在 `admin-web/`，插件运行目录是 `server/plugin/`，默认端口 `8791`。

## 5 分钟本机跑通

> 本节是本机/内网试用路径，不是生产部署。生产请直接看 [生产部署手册](docs/deploy-production.md)。

准备：PHP 8.4+（含 `pdo_pgsql` 或 `pdo_mysql`）、PostgreSQL 15+（推荐，示例覆盖 15/17）或 MySQL 8.4 LTS、一个空数据库。使用源码时还需要 Composer、Node.js 24+ 与 pnpm；使用发行 tar 包时依赖和前端产物已经带好。

### 1. 拿代码或发行包

源码：

```bash
git clone https://github.com/supdger/sandadmin.git
cd sandadmin
cd server && composer install --no-dev --optimize-autoloader
cd ../admin-web && pnpm install --frozen-lockfile && pnpm build
cd .. && cp -R admin-web/dist/. server/public/
```

发行包：

```bash
tar -xzf sandadmin-<版本>.tar.gz
cd sandadmin-<版本>
```

### 2. 启动后端

```bash
cd server
php start.php start -d
```

### 3. 打开网页安装向导

浏览器打开 `http://127.0.0.1:8791/install`，按页面填写：

1. 数据库类型、地址、端口、库名、账号、密码；
2. 站点地址，本机试用是 `http://127.0.0.1:8791`；
3. 初始管理员账号、姓名和密码。

向导会自动生成密钥、写入精简 `server/.env`、执行迁移并创建管理员。不需要手工复制 `.env.example`，也不需要手搓密钥。

### 4. 登录使用

安装完成后打开 `http://127.0.0.1:8791`，用刚创建的管理员登录。

```bash
php start.php status   # 看状态
php start.php stop     # 停止
php start.php reload   # 重载
```

## 生产部署

生产不要使用源码目录直接跑。使用 `sandadmin-<版本>.tar.gz` 编译制品，并按 [docs/deploy-production.md](docs/deploy-production.md) 完成：

- PostgreSQL 15+（示例覆盖 15/17）或 MySQL 8.4 配置；
- `8791` 只在本机反代；
- Nginx/宝塔 HTTPS 配置；
- 生产发号配置；
- 只读源码与插件安装边界；
- Docker 容器日志 50m×5、宿主机 logrotate、MySQL binlog 自动过期。

现成的反代模板在 [docs/deploy/](docs/deploy/README.md)。

## 自动化与生产安装

本机试用优先网页向导；脚本化环境和正式生产用命令行（生产原因见部署手册）：

```bash
cd server
php webman sand:doctor
php webman sand:install --help
```

按 `--help` 传数据库参数；密码不放命令行，使用 `SAND_INSTALL_DB_PASSWORD` / `SAND_INSTALL_ADMIN_PASSWORD`。两个密码都必须非空且不能全是空白，安装器逐字节透传、不裁剪、不回显；它同样会自动生成密钥并写精简 `.env`。

## 配置口径

`.env` 只放环境差异项：数据库/Redis、站点地址、端口、实例数、外部服务地址、TLS 路径和密钥。固定框架配置与业务默认值放 `config/`；密钥由安装器生成。真实 `.env` 不要提交、截图或贴进日志。

## 目录说明

| 路径 | 用途 |
| --- | --- |
| `server/` | 标准 Webman 宿主；`server/plugin/sandadmin/src/` 是 1.x 内核权威源码，`server/app/` 是薄壳 |
| `server/public/` | 发行包中的后台静态产物，生产 Nginx 指向这里 |
| `admin-web/` | 唯一管理端前端源码；源码构建时产物是 `admin-web/dist` |
| `server/plugin/` | 未发包代码与插件运行目录 |
| `server/vendor/` | 只接发布到 Packagist 并写进 `server/composer.json` 的标准 Webman 组件 |
| `contract/` | OpenAPI 与接口约定 |
| `docs/` | 安装、生产部署、反代模板与排错 |
| `docker-compose.prod.yml` | 生产 Docker 参考编排，含日志与 MySQL binlog 防爆磁盘基线 |
| `catalog.json` | 插件目录元数据 |

## 文档

- [5 分钟外的安装详解](docs/install.md)
- [生产部署手册](docs/deploy-production.md)
- [宝塔 / Nginx 反代模板](docs/deploy/README.md)
- [常见报错速查](docs/deploy/troubleshooting.md)
- [部署边界与升级纪律](DEPLOYMENT.md)
- [贡献与 DCO](CONTRIBUTING.md)
- [安全政策](SECURITY.md)
- [AI 开发入口](AGENTS.md)

## 来源与许可证

SandAdmin 衍生自 [SaiAdmin 6.x](https://github.com/saithink/saiadmin/tree/6.x)，底层遵循 [Webman 官方规范](https://www.workerman.net/webman) 与 [Webman 插件规范](https://www.workerman.net/plugin/242)。本仓使用 MIT 许可证；上游和第三方组件的版权与许可见 [LICENSE](LICENSE) 和 [NOTICE](NOTICE)。贡献使用 DCO（`git commit -s`），不使用单独 CLA。
