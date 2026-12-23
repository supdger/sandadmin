# SandAdmin 1.x 生产部署手册

本文面向正式环境。试用或开发请先看 [../README.md](../README.md) 与 [install.md](install.md)；本文的目标是：服务能长期跑、源码不被运行期改写、日志和数据库日志不会把磁盘写满。

## 1. 先确认支持矩阵

| 组件 | 生产要求 | 说明 |
| --- | --- | --- |
| PHP | 8.4+ | 需要 `pdo_pgsql` 或 `pdo_mysql`，按实际数据库二选一 |
| PostgreSQL | 15+，示例覆盖 15/17 | 推荐使用 PostgreSQL；低于 15 不支持 |
| MySQL | 8.4 LTS | 低于 8.4 不支持；必须配置 binlog 过期清理 |
| 后端端口 | `8791` | 只监听本机或只绑到 `127.0.0.1`，公网入口交给 Nginx |
| 前端 | 发行包内的 `server/public` | 发行包会把前端构建产物并入 `server/public`；不要再到 `admin-web/dist` 找生产静态文件 |
| Redis | 按启用项配置 | 会话、缓存或限流选择 Redis 驱动时才需要 |

生产只使用 CI 或发布流程产出的 `sandadmin-<版本>.tar.gz` 编译制品。直接用源码目录跑生产，会把依赖、测试和开发文件一起带上去，不属于本文支持的方式。

## 2. 编译制品的目录事实

发行 tar 包解压后顶层目录形如 `sandadmin-<版本>/`：

| 路径 | 生产口径 |
| --- | --- |
| `server/` | Webman 宿主，入口是 `server/start.php` |
| `server/vendor/` | 已随包构建好的生产依赖，不要在生产再跑 Composer |
| `server/public/` | 后台前端静态产物，Nginx 的 `root` 指这里 |
| `server/runtime/` | 唯一应持续写入的应用状态目录：日志、pid、上传文件、安装锁 |
| `server/plugin/` | 插件运行目录；生产编译制品不在网页或生产 CLI 安装、升级、卸载插件 |

`admin-web/` 是源码仓库里的前端源码目录。构建发行包时，前端产物已经复制进 `server/public`，随后 `admin-web/dist` 会从发行包中删除；所以生产模板统一使用 `server/public`。

## 3. 准备数据库

### PostgreSQL 15/17

在数据库服务器上准备一个空库和最小权限账号：

```sql
CREATE USER sandadmin WITH PASSWORD '换成强密码';
CREATE DATABASE sandadmin OWNER sandadmin;
```

安装向导或命令行安装参数：

- 类型：`pgsql`
- 主机：数据库地址；Docker 示例编排中是 `postgres17` 或 `postgres15`
- 端口：`5432`
- 库名：`sandadmin`
- 账号：`sandadmin`

跨机器连接生产数据库时启用 TLS，并按安装界面填写 CA、客户端证书和私钥路径。

### MySQL 8.4

```sql
CREATE DATABASE sandadmin CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;
CREATE USER 'sandadmin'@'%' IDENTIFIED BY '换成强密码';
GRANT ALL PRIVILEGES ON `sandadmin`.* TO 'sandadmin'@'%';
FLUSH PRIVILEGES;
```

安装参数：类型 `mysql`，端口 `3306`；Docker 示例编排中的主机名是 `mysql84`。生产账号只授权 `sandadmin` 这一个库，不要用 root 跑业务。

#### MySQL binlog 防爆磁盘硬配置

在 MySQL 服务器的 `my.cnf` 或实例参数中配置：

```ini
[mysqld]
binlog_expire_logs_seconds=604800
max_binlog_size=100M
```

`604800` 秒是 7 天。改完重启 MySQL，并确认：

```sql
SHOW VARIABLES LIKE 'binlog_expire_logs_seconds';
SHOW VARIABLES LIKE 'max_binlog_size';
```

使用本仓 Docker 示例时，这两项已经写进 `docker-compose.prod.yml`，不要删除。没有 binlog 过期时间，异常复制、频繁写入或备份策略失误可能把磁盘写满。

#### PostgreSQL 磁盘提醒

PostgreSQL 会按检查点和 WAL 保留规则清理 WAL，但失效复制槽、归档失败或备份目标写满仍会撑爆磁盘。生产要监控 `pg_stat_replication`、复制槽滞后、归档失败与 `df -h`；不要把 `max_wal_size` 当成清理保留天数。

## 4. 首次安装

### 4.1 放置发行包

示例路径可按实际环境调整：

```bash
sudo mkdir -p /opt/sandadmin/releases
sudo tar -xzf sandadmin-<版本>.tar.gz -C /opt/sandadmin/releases
sudo ln -sfn /opt/sandadmin/releases/sandadmin-<版本> /opt/sandadmin/current
```

### 4.2 启动安装进程

```bash
cd /opt/sandadmin/current/server
SANDADMIN_SERVER_LISTEN=http://127.0.0.1:8791 php start.php start -d
```

命令前的 `SANDADMIN_SERVER_LISTEN` 只覆盖这一次安装窗口，让安装进程不监听公网网卡。只从受信网络打开 `http://127.0.0.1:8791/install`；在远程服务器上优先用 SSH 隧道：

```bash
ssh -L 8791:127.0.0.1:8791 <服务器登录名>@<服务器地址>
```

安装向导会填写数据库、站点地址和初始管理员，并自动生成密钥、写入精简 `server/.env`、执行迁移、创建管理员。不要手工复制 `.env.example`，不要手搓密钥，也不要把安装入口直接暴露到公网。

安装完成后：

```bash
cd /opt/sandadmin/current/server
php start.php stop
```

### 4.3 生产环境前必须补齐发号配置

安装向导默认值偏向单机开箱：`APP_ENV=local`、`SANDADMIN_INSTANCES=1`、`SAND_IDGEN_ALLOCATION_MODE=standalone`。这个 standalone 模式只允许非生产单实例；把 `APP_ENV` 改成 `production` 前，必须先配置 `fixed` 或 `lease` 发号，否则生产启动会拒绝。

生产 `.env` 至少要核对：

```dotenv
APP_ENV=production
APP_DEBUG=false
SANDADMIN_SERVER_PORT=8791
SANDADMIN_SERVER_LISTEN=http://127.0.0.1:8791
SAND_SITE_ORIGIN=https://admin.example.com
SANDADMIN_INSTANCES=1
```

发号配置不是可选项，`fixed` 与 `lease` 二选一：

| 键 | 要求 |
| --- | --- |
| `SAND_IDGEN_ALLOCATION_MODE` | `fixed` 或 `lease`；`lease` 不得填 `SAND_IDGEN_NODE_ID` |
| `SAND_IDGEN_DOMAIN_KEY` / `SAND_IDGEN_DEPLOYMENT_KEY` | 发号域与本部署永久归属键 |
| `SAND_IDGEN_NODE_RANGE` | 已登记的闭区间，例如 `0-1023` |
| `SAND_IDGEN_NODE_ID` | 仅 `fixed` 必填，且必须落在号段内 |
| `SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS` | 推荐 `10`，允许范围 1–100 |
| `SAND_IDGEN_REGISTRY_URL` | 指向权威写主的 DBAL DSN；PG 要 `sslmode=verify-full`，MySQL 要 CA 与服务器证书校验 |
| `SAND_IDGEN_WITNESS_URL` | 独立见证端 HTTPS 根地址 |
| `SAND_IDGEN_WITNESS_CA` / `SAND_IDGEN_WITNESS_CERT` / `SAND_IDGEN_WITNESS_KEY` | mTLS 文件绝对路径 |
| `SAND_IDGEN_PRODUCTION_EVIDENCE` | 生产启用证据引用，按你的发布审批链填写 |

这些值来自你的发号登记库和独立见证端部署，不能照抄示例编造。还没准备好 witness 与号段登记时，不要把实例标成生产，也不要按生产开放。

## 5. 宿主机 Nginx + systemd 部署

### 5.1 文件权限与只读源码边界

安装完成后，按这个原则收口：

- 发行包源码、`server/vendor/`、`server/plugin/`、`server/public/` 归 root 或部署账号所有，运行账号只读；
- `server/runtime/` 归运行账号可写，并单独持久化备份其中的上传文件；
- `server/.env` 只允许运行账号和部署管理组读取，权限建议 `0640`；
- 不在生产执行插件安装、升级、卸载；生产只保留查看、启用、停用。要加插件，先在未编译的隔离/构建环境验签、安装、验收，再随新一轮受控发布进入生产。

这能同时满足两个目标：运行期不能改源码；即使后台账号被盗，也不能借网页通道把新 PHP 代码写进生产。

### 5.2 systemd 示例

`/etc/systemd/system/sandadmin.service`：

```ini
[Unit]
Description=SandAdmin Webman service
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=/opt/sandadmin/current/server
ExecStart=/usr/bin/php start.php start
Restart=always
RestartSec=3
TimeoutStopSec=40
LimitNOFILE=65536

[Install]
WantedBy=multi-user.target
```

启用：

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now sandadmin
systemctl status sandadmin --no-pager
```

PHP 路径用 `command -v php` 核对；不是 `/usr/bin/php` 就改 `ExecStart`。

### 5.3 Nginx

复制 [deploy/nginx-sandadmin.conf](deploy/nginx-sandadmin.conf)，只改域名、项目路径和证书路径。关键行必须是：

```nginx
root /opt/sandadmin/current/server/public;
proxy_pass http://127.0.0.1:8791;
```

`proxy_pass` 末尾不能多写 `/`。检查并加载：

```bash
sudo nginx -t
sudo systemctl reload nginx
```

`server/.env` 中的 `SAND_SITE_ORIGIN` 必须与浏览器最终地址完全一致，例如 `https://admin.example.com`，末尾不带 `/`。同机 Nginx 时，`SAND_TRUSTED_PROXIES` 填 `127.0.0.1/32`；有 CDN 或负载均衡时只填真实代理地址段。

宝塔部署同理，使用 [deploy/baota-sandadmin.conf](deploy/baota-sandadmin.conf)，但静态根仍然是 `server/public`。

## 6. Docker 生产参考编排

仓库提供 [../docker-compose.prod.yml](../docker-compose.prod.yml) 与 [../docker/prod/Dockerfile](../docker/prod/Dockerfile)。它不是一键公开暴露的玩具环境，而是生产参考模板，特点是：

- 正式 `sandadmin` 容器用只读 rootfs，发行包整树以 `:ro` 挂载；
- 只有 `server/runtime` 单独可写；
- `sandadmin-setup` 只在首次安装窗口启动，装完立即停止；
- PostgreSQL 17、PostgreSQL 15、MySQL 8.4 是三个互斥 profile，只能选一个；
- 每个服务都强制 `json-file` 日志 `max-size: "50m"`、`max-file: "5"`；
- MySQL 服务内置 `binlog_expire_logs_seconds=604800` 与 `max_binlog_size=100M`。

### 6.1 准备变量和目录

在编排文件所在目录创建本地 `.env.compose`（不要提交、不要外发）：

```dotenv
SANDADMIN_RELEASE_DIR=/opt/sandadmin/current
SANDADMIN_RUNTIME_DIR=/srv/sandadmin/runtime
SAND_DB_PASSWORD=换成强密码
```

准备目录。`33:33` 是 Debian PHP 镜像里的 `www-data`；安装器需要在首次安装窗口原子写入 `server/.env` 和 `server/runtime`。

```bash
sudo mkdir -p /opt/sandadmin/current/server/runtime /srv/sandadmin/runtime
sudo chown -R 33:33 /opt/sandadmin/current /srv/sandadmin/runtime
```

`/opt/sandadmin/current/server/runtime` 必须先作为空挂载点存在；Docker 不能在只读制品树里自动补这个目录，少了它正式容器会启动失败。

### 6.2 选择一种数据库并启动

PostgreSQL 17：

```bash
docker compose --env-file .env.compose -f docker-compose.prod.yml --profile pgsql17 up -d postgres17
```

PostgreSQL 15：

```bash
docker compose --env-file .env.compose -f docker-compose.prod.yml --profile pgsql15 up -d postgres15
```

MySQL 8.4：

```bash
docker compose --env-file .env.compose -f docker-compose.prod.yml --profile mysql84 up -d mysql84
```

这三个数据库不要同时启动。已有外部数据库时跳过这一步，编排只启动应用。

### 6.3 首次安装窗口

```bash
docker compose --env-file .env.compose -f docker-compose.prod.yml build sandadmin
docker compose --env-file .env.compose -f docker-compose.prod.yml --profile setup up -d sandadmin-setup
```

用 SSH 隧道打开 `http://127.0.0.1:8791/install`。数据库主机按 profile 填 `postgres17`、`postgres15` 或 `mysql84`；外部数据库填真实主机。安装完成后立即停止安装容器：

```bash
docker compose --env-file .env.compose -f docker-compose.prod.yml --profile setup stop sandadmin-setup
```

安装窗口结束后，先把制品树从安装期的 `33:33` 收回 root；运行状态仍只留在独立的 `/srv/sandadmin/runtime`：

```bash
sudo chown -R root:root /opt/sandadmin/current/
sudo chown -R 33:33 /srv/sandadmin/runtime
sudo chown root:33 /opt/sandadmin/current/server/.env
sudo chmod 0640 /opt/sandadmin/current/server/.env
```

按第 4.3 节改好 `/opt/sandadmin/current/server/.env` 的生产值，再启动正式容器。**Docker 例外**：容器内不能把 `SANDADMIN_SERVER_LISTEN` 写成 `127.0.0.1`，否则宿主机端口转发进不来；删掉这一行使用默认 `0.0.0.0`，或明确写成 `http://0.0.0.0:8791`。

```bash
docker compose --env-file .env.compose -f docker-compose.prod.yml --profile pgsql17 up -d sandadmin
```

最后一行以 PostgreSQL 17 为例；用其他数据库时换成对应 profile。应用容器进程在容器内监听 `0.0.0.0`（否则 Docker 端口转发进不来），但 compose 只把端口发布到宿主机 `127.0.0.1:8791`，公网入口仍由宿主机 Nginx 反代。

### 6.4 Docker 日志基线

`docker-compose.prod.yml` 中每个服务都必须保留：

```yaml
logging:
  driver: json-file
  options:
    max-size: "50m"
    max-file: "5"
```

单个服务最多约保留 250 MiB 当前与压缩前滚动日志（实际磁盘占用还受 Docker 管理影响）。改派生编排时不能删除上限；如果改用 `local` 或其他 driver，也必须设置等价的大小与份数上限。

检查配置不启动容器：

```bash
docker compose --env-file .env.compose -f docker-compose.prod.yml config --quiet
```

## 7. 宿主机 logrotate 基线

应用内已经按 retention 清理 `webman.log`、`security.log` 及按日期滚动的应用日志；但 Workerman 的 `workerman.log` 与 `stdout.log` 仍可能在异常刷屏时快速增长。宿主机部署必须再加一层 logrotate。

复制 [deploy/logrotate-sandadmin.conf](deploy/logrotate-sandadmin.conf) 到 `/etc/logrotate.d/sandadmin`，改项目路径和运行用户。核心策略：

- `daily` 且 `maxsize 50M`；
- `rotate 5`；
- `copytruncate`，不要求重启 Webman；
- 不接管应用已按日期轮转和 retention 清理的 `webman-*.log`、`security-*.log`，避免双重轮转。

手工验证语法：

```bash
sudo logrotate -d /etc/logrotate.d/sandadmin
```

再检查磁盘：

```bash
df -h
sudo du -sh /opt/sandadmin/current/server/runtime/logs
```

## 8. 升级、备份与回退

1. 升级前确认数据库备份或快照可用；拿不到恢复点就不迁移。
2. 停流量或进入维护窗口，替换到新的 `sandadmin-<版本>` 目录并切换 `current` 符号链接。
3. 迁移只走仓库声明的 CLI 入口；不要在网页终端或手工 SQL 里迁移生产库。
4. 升级后先查 `/health/live`、`/health/ready`，再按普通用户视角验收登录、核心菜单、表单保存、上传/下载、流式输出、退出登录。
5. 生产回退 = 切回上一版制品并按需恢复备份；不要把迁移回退脚本当常规生产回滚手段。
6. 旧版本目录至少保留上一版；确认新版本稳定后再按保留策略清理。

## 9. 上线前核对清单

- [ ] 数据库是 PostgreSQL 15/17 或 MySQL 8.4，库为空或有明确备份；
- [ ] MySQL 已确认 `binlog_expire_logs_seconds` 与 `max_binlog_size`；
- [ ] `server/public/index.html` 存在，Nginx `root` 指向 `server/public`；
- [ ] `/api/` 反代到 `127.0.0.1:8791`，`proxy_pass` 末尾没有 `/`；
- [ ] `.env` 是 `APP_ENV=production`、`APP_DEBUG=false`，端口 `8791`，站点源无尾斜杠；
- [ ] 生产 `fixed` 或 `lease` 发号配置完整，未使用 standalone；
- [ ] 源码和插件目录对运行账号只读，只有 `server/runtime` 可写；
- [ ] Docker 每个服务都有 50m×5 日志上限，或宿主机 logrotate 已生效；
- [ ] 上传目录不放在可执行 PHP 的 Web 根下；
- [ ] 安装容器或安装入口已关闭，临时截图、日志、测试报告和 `output/` 已清理；
- [ ] 普通用户视角全站验收完成。
