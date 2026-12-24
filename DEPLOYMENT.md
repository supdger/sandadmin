# SandAdmin 部署边界与升级纪律

这是一份短的运维口径。第一次安装先看 [README.md](README.md) 和 [docs/install.md](docs/install.md)；正式环境完整步骤看 [docs/deploy-production.md](docs/deploy-production.md)；宝塔/Nginx 配置直接复制 [docs/deploy/](docs/deploy/README.md)。

## 支持矩阵

| 组件 | 支持下限 | 说明 |
| --- | --- | --- |
| PHP | 8.4 | Webman/Workerman 常驻进程运行 |
| PostgreSQL | 15+，示例覆盖 15/17 | 推荐的首装数据库 |
| MySQL | 8.4 LTS | 低于 8.4 不属于支持范围；必须配置 binlog 过期清理 |
| Node.js / pnpm | Node 24+ / 以 `admin-web/package.json` 为准 | 只在源码构建前端时需要，不是发行包运行期依赖 |
| Redis | 按启用项配置 | 会话、缓存或限流选择 Redis 驱动时才必需 |

不支持的部署依赖：PostgreSQL 15 以下、MySQL 8.4 LTS 以下、服务端 SQLite、分布式数据库、未验证的数据库代理层。

## 目录与进程边界

- `server/` 是标准 Webman 宿主；入口是 `server/start.php`。
- 发行包前端静态产物在 `server/public`；生产由 Nginx/宝塔直接托管。`admin-web/` 只是源码仓库里的前端源码目录。
- 后端 API 固定监听 `8791`；反向代理把 `/api/` 转到 `127.0.0.1:8791`。
- 只有发布到 Packagist 并写进 `server/composer.json` 的标准 Webman 组件才进 `server/vendor/`；未发包代码全部放 `server/plugin/`。
- 生产编译制品只有插件查看、启用、停用；安装、升级、卸载只在未编译的隔离/构建环境做，验证后随受控发布进入生产。
- 上传文件默认在 Web 根之外（当前配置为 `server/runtime/files`；生产实际状态目录应持久化在制品外，通常是 `/srv/sandadmin/runtime/files`）。私有附件一律只经 `/api/admin/v1/files/{file_id}/download` 鉴权下载；禁止为 `server/runtime/files` 或 `/uploads/` 配置任何 Nginx/宝塔静态直出。使用旧配置升级时，必须先删除原有的 `/uploads/` `location`/`alias` 并 reload Nginx，再上线新版本。
- 生产运行期只有 `server/runtime/` 指向的外部持久目录应持续写入；源码、`server/vendor/`、`server/plugin/` 与 `server/public/` 对运行账号只读。
- `server/.env` 应指向制品外的 `.env` 主文件（通常是 `/srv/sandadmin/config/env`），避免切换发行目录时丢生产配置。

## 环境配置底线

生产 `.env` 至少要核对：

- `APP_ENV=production`、`APP_DEBUG=false`；
- `DB_*` 指向受支持数据库，密码不是占位值；生产数据库 TLS 使用 `verify-full`；
- `SANDADMIN_SERVER_PORT=8791`；宿主机直接运行时 `SANDADMIN_SERVER_LISTEN=http://127.0.0.1:8791`；
- `SAND_SITE_ORIGIN` 与最终访问地址完全一致（scheme、host、端口，无尾斜杠）；
- `SAND_TRUSTED_PROXIES` 只填真实反向代理 IP/CIDR；没有可信代理就留空；
- 发号使用 `fixed` 或 `lease`；standalone 只允许非生产单实例；
- 会话、缓存、限流、文件存储与实例数匹配；多实例不能用本机 file 系列驱动蒙混。

真实 `.env`、密钥、token 不进仓库、不进截图、不进日志。

## 日志与磁盘底线

- Docker 部署必须使用 [docker-compose.prod.yml](docker-compose.prod.yml) 或等效配置，为每个容器设置 `json-file` 的 `max-size: "50m"`、`max-file: "5"`。
- 宿主机部署必须按 [docs/deploy/logrotate-sandadmin.conf](docs/deploy/logrotate-sandadmin.conf) 给 `workerman.log` 与 `stdout.log` 加轮转上限。
- MySQL 必须设置 `binlog_expire_logs_seconds`（示例 604800 秒）与 `max_binlog_size`，并确认生效。
- PostgreSQL 要监控复制槽滞后、归档失败和磁盘余量；不要把 `max_wal_size` 当成保留天数。

## 升级与回退

1. 升级前先确认数据库备份或快照可用；拿不到恢复点就不要迁移。
2. 先停流量或进入维护窗口，再替换编译制品；不要在生产重新跑 Composer/pnpm。切换 `current` 前，按生产手册把外部 `.env` 与 `runtime` 接进新版制品；
3. 迁移只走仓库声明的 CLI 入口；不使用网页终端、不手工执行来历不明的 SQL。
4. 生产回退 = 切回上一版可用制品并按需恢复备份；不要把迁移回退脚本当常规生产回滚手段。
5. 升级后按普通使用者视角验收全站：登录、核心菜单、表单保存、上传/下载、流式输出、退出登录。

## 明确不做

- 不在生产开放网页终端或执行包内任意 PHP/SQL；
- 不让插件直写内核表、私带登录/权限/用户体系或私有迁移账本；
- 不在生产安装、升级、卸载插件；
- 不把上传目录放在可执行 PHP 的 Web 根下；
- 不为开发联调擅自启动独立 MySQL/PostgreSQL 容器；只有自动化测试可以在受控 CI/测试脚本里使用 Docker；
- 不在任务结束后留下临时截图、日志、报告、测试残留或 `output/`。

## 上线前最少核对

- [ ] 数据库版本在支持矩阵内，空库/备份/账号权限正确；
- [ ] MySQL binlog 过期与单文件上限已生效；
- [ ] `.env` 已填 8791、数据库、`SAND_SITE_ORIGIN` 与生产发号配置，无占位口令；
- [ ] `server/public/index.html` 存在且页面可由 Nginx 直接打开；
- [ ] `/api/` 反代到 `127.0.0.1:8791`，SSE 关闭缓冲；
- [ ] Docker 50m×5 或宿主机 logrotate 已生效；
- [ ] 上传大小限制、超时、客户端 IP 与 HTTPS 转发头正确；
- [ ] 安装/迁移命令执行完成，管理员能登录；
- [ ] 全站人工视角验收完成，临时文件已清理。
