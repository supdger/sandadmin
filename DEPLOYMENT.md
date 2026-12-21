# SandAdmin 部署边界与升级纪律

这是一份短的运维口径。第一次安装先看 [README.md](README.md) 和 [docs/install.md](docs/install.md)；宝塔/Nginx 配置直接复制 [docs/deploy/](docs/deploy/README.md)。

## 支持矩阵

| 组件 | 支持下限 | 说明 |
| --- | --- | --- |
| PHP | 8.4 | Webman/Workerman 常驻进程运行 |
| PostgreSQL | 15+ | 推荐的首装数据库 |
| MySQL | 8.4 LTS+ | 低于 8.4 不属于支持范围 |
| Node.js / pnpm | Node 24 LTS / 以 `admin-web/package.json` 为准 | 只在源码构建前端时需要，不是运行期依赖 |
| Redis | 按启用项配置 | 会话、缓存或限流选择 Redis 驱动时才必需 |

不支持的部署依赖：PostgreSQL 15 以下、MySQL 8.4 LTS 以下、服务端 SQLite、分布式数据库、未验证的数据库代理层。

## 目录与进程边界

- `server/` 是标准 Webman 宿主；入口是 `server/start.php`。
- `server/public` 是前端静态产物；简单部署由后端 8791 直接托管，公网 HTTPS 部署可由 Nginx/宝塔直接托管。
- 后端 API 固定监听 `8791`；反向代理把 `/api/` 转到 `127.0.0.1:8791`。
- 只有发布到 Packagist 并写进 `server/composer.json` 的标准 Webman 组件才进 `server/vendor/`；未发包代码全部放 `server/plugin/`。
- 上传文件默认在 Web 根之外（当前配置为 `server/runtime/files`）。不要因为图方便把上传目录暴露成可执行 PHP 的目录；需要静态直出时只用 `docs/deploy/` 的 `/uploads/` 只读 alias，并确认该目录禁止执行脚本。

## 环境配置底线

`.env` 至少要核对：

- 普通单机安装保留安装器写入的 `APP_ENV` 和 `APP_DEBUG=false`，不要手改；只有使用正式发行制品、并另外配好 fixed/lease 发号与独立见证时，才把环境切到 `production`；
- `DB_*` 指向受支持数据库，密码不是占位值；
- `SANDADMIN_SERVER_PORT=8791`；
- `SAND_SITE_ORIGIN` 与最终访问地址完全一致（scheme、host、端口，无尾斜杠）；
- `SAND_TRUSTED_PROXIES` 只填真实反向代理 IP/CIDR；没有可信代理就留空；
- 会话、缓存、限流、文件存储与实例数匹配；多实例不能用本机 file 系列驱动蒙混。

真实 `.env`、密钥、token 不进仓库、不进截图、不进日志。

## 升级与回退

1. 升级前先确认数据库备份或快照可用；拿不到恢复点就不要迁移。
2. 先停流量或进入维护窗口，再替换代码、安装依赖、构建或放置 `server/public/index.html`。
3. 迁移只走仓库声明的 CLI 入口；不使用网页终端、不手工执行来历不明的 SQL。
4. 生产回退 = 切回上一版可用制品并按需恢复备份；不要把迁移回退脚本当常规生产回滚手段。
5. 升级后按普通使用者视角验收全站：登录、核心菜单、表单保存、上传/下载、流式输出、退出登录。

## 明确不做

- 不在生产开放网页终端或执行包内任意 PHP/SQL；
- 不让插件直写内核表、私带登录/权限/用户体系或私有迁移账本；
- 不把上传目录放在可执行 PHP 的 Web 根下；
- 不为开发联调擅自启动独立 MySQL/PostgreSQL 容器；只有自动化测试可以在受控 CI/测试脚本里使用 Docker；
- 不在任务结束后留下临时截图、日志、报告、测试残留或 `output/`。

## 上线前最少核对

- [ ] 数据库版本在支持矩阵内，空库/备份/账号权限正确；
- [ ] `.env` 已填 8791、数据库和 `SAND_SITE_ORIGIN`，无占位口令；
- [ ] `server/public/index.html` 存在，8791 直开或 Nginx 打开都不是 404；
- [ ] `/api/` 反代到 `127.0.0.1:8791`，SSE 关闭缓冲；
- [ ] 上传大小限制、超时、客户端 IP 与 HTTPS 转发头正确；
- [ ] 安装/迁移命令执行完成，管理员能登录；
- [ ] 全站人工视角验收完成，临时文件已清理。
