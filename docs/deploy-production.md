# SandAdmin 1.x 生产部署手册

本文面向正式环境。试用或开发请先看 [../README.md](../README.md) 与 [install.md](install.md)；本文的目标是：服务能长期跑、源码不被运行期改写、升级不丢配置和上传文件、日志和数据库日志不会把磁盘写满。

## 1. 先确认支持矩阵

| 组件 | 生产要求 | 说明 |
| --- | --- | --- |
| PHP | 8.4+ | 需要 `pdo_pgsql` 或 `pdo_mysql`，按实际数据库二选一 |
| PostgreSQL | 15+，示例覆盖 15/17 | 推荐使用 PostgreSQL；低于 15 不支持 |
| MySQL | 8.4 LTS | 低于 8.4 不支持；必须配置 binlog 过期清理；当前首装受第 3 节已知内核边界限制 |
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
| `server/runtime/` | 运行状态入口：日志、pid、上传文件、安装锁；生产应指向制品外的持久目录 |
| `server/.env` | 本机环境配置入口；生产应指向制品外的持久主文件 |
| `server/plugin/` | 插件运行目录；生产编译制品不在网页或生产 CLI 安装、升级、卸载插件 |

`admin-web/` 是源码仓库里的前端源码目录。构建发行包时，前端产物已经复制进 `server/public`，随后 `admin-web/dist` 会从发行包中删除；所以生产模板统一使用 `server/public`。

推荐的状态目录布局：

```text
/opt/sandadmin/releases/sandadmin-<版本>/   # 只读制品
/opt/sandadmin/current                     # 指向当前制品的符号链接
/srv/sandadmin/runtime/                    # 持久运行状态
/srv/sandadmin/config/env                  # 持久 .env 主文件
```

每版制品里的 `server/runtime` 和 `server/.env` 都应是指向 `/srv/sandadmin/` 的入口。这样切换 `current` 到新版制品时，配置、上传文件、日志和安装锁不会留在旧版目录里。

## 3. 准备数据库

### PostgreSQL 15/17

在数据库服务器上准备一个空库和最小权限账号：

```sql
CREATE USER sandadmin WITH PASSWORD '换成强密码';
CREATE DATABASE sandadmin OWNER sandadmin;
```

安装参数：

- 类型：`pgsql`
- 主机：数据库地址；Docker 示例编排中是 `postgres17` 或 `postgres15`
- 端口：`5432`
- 库名：`sandadmin`
- 账号：`sandadmin`

生产数据库连接必须使用 `verify-full` TLS。数据库服务器要启用 TLS，服务端证书必须能被客户端 CA 验证，并且证书主机名要匹配你填写的数据库主机。 PostgreSQL 示例：

```conf
ssl = on
ssl_cert_file = '/etc/postgresql/server.crt'
ssl_key_file = '/etc/postgresql/server.key'
```

网页安装向导出于安全原因不接收服务器证书文件路径；生产首次安装请用 `php webman sand:install` 命令行，并通过 `--db-tls-ca` 传入 CA。数据库要求客户端证书时，再传 `--db-tls-cert` 与 `--db-tls-key`。

### MySQL 8.4

```sql
CREATE DATABASE sandadmin CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;
CREATE USER 'sandadmin'@'%' IDENTIFIED BY '换成强密码';
GRANT ALL PRIVILEGES ON `sandadmin`.* TO 'sandadmin'@'%';
FLUSH PRIVILEGES;
```

安装参数：类型 `mysql`，端口 `3306`；Docker 示例编排中的主机名是 `mysql84`。生产账号只授权 `sandadmin` 这一个库，不要用 root 跑业务。

MySQL 生产 TLS 示例：

```ini
[mysqld]
require_secure_transport=ON
ssl_ca=/etc/mysql/ca.crt
ssl_cert=/etc/mysql/server.crt
ssl_key=/etc/mysql/server.key
```

MySQL 生产首装与运行时都必须使用 `verify-full`。安装器会把 CA 作为 PDO TLS 选项传给 Doctrine `pdo_mysql` 连接；业务连接继续使用只授权 `sandadmin` 库的账号，不要为了安装改拿 root 跑应用，也不要为了绕过证书校验改成 `disable`。如果从空库首装失败，先核对 CA、证书主机名、账号和 `require_secure_transport=ON`，不要改用明文连接。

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
sudo tar -xzf sandadmin-<版本>.tar.gz -C /opt/sandadmin/releases --no-same-owner
sudo ln -sfn /opt/sandadmin/releases/sandadmin-<版本> /opt/sandadmin/current
```

### 4.2 用命令行完成首次安装

生产不要先打开网页安装入口。命令行安装不会生成网页安装令牌，也不会暴露 `/install`；密码会在终端隐藏输入，不写进命令行历史。

以 PostgreSQL 为例：

```bash
cd /opt/sandadmin/current/server
sudo php webman sand:install \
  --db-type=pgsql \
  --db-host=<数据库主机> \
  --db-port=5432 \
  --db-name=sandadmin \
  --db-user=sandadmin \
  --db-tls-mode=verify-full \
  --db-tls-ca=/etc/sandadmin/db-ca.crt \
  --admin-username=admin \
  --admin-phone=<管理员手机号> \
  --admin-nickname=<管理员姓名>
```

数据库要求客户端证书时，增加 `--db-tls-cert` 与 `--db-tls-key`。完整参数以 `php webman sand:install --help` 为准。MySQL 参数是 `--db-type=mysql`、`--db-port=3306`；CA 必须能验证 `mysql84`（或你的外部数据库主机名）对应的服务端证书。

安装器会自动生成密钥、写入精简 `server/.env`、执行迁移并创建初始管理员。不要手工复制 `.env.example`，不要手搓密钥。

### 4.3 把配置和运行状态移出制品目录

安装刚完成时，`server/.env` 和 `server/runtime` 还在当前制品里。立即移到持久位置，再把制品内的同名入口改成符号链接：

```bash
sudo mkdir -p /srv/sandadmin/runtime /srv/sandadmin/config
sudo cp -a /opt/sandadmin/current/server/runtime/. /srv/sandadmin/runtime/
sudo mv /opt/sandadmin/current/server/.env /srv/sandadmin/config/env
sudo rm -rf /opt/sandadmin/current/server/runtime
sudo chown -R root:root /opt/sandadmin/releases/sandadmin-<版本>
sudo ln -s /srv/sandadmin/runtime /opt/sandadmin/current/server/runtime
sudo ln -s /srv/sandadmin/config/env /opt/sandadmin/current/server/.env
sudo chown -R www-data:www-data /srv/sandadmin/runtime
sudo chown root:www-data /srv/sandadmin/config/env
sudo chmod 0640 /srv/sandadmin/config/env
```

顺序不能乱：先移出状态并删除制品里的临时 `runtime` 目录，再收回制品树属主，最后建两个符号链接。以后改配置只改 `/srv/sandadmin/config/env`；它就是当前 `server/.env` 指向的同一个文件。

### 4.4 生产环境前必须补齐发号配置

安装器默认值偏向单机开箱：`APP_ENV=local`、`SANDADMIN_INSTANCES=1`、`SAND_IDGEN_ALLOCATION_MODE=standalone`。这个 standalone 模式只允许非生产单实例；把 `APP_ENV` 改成 `production` 前，必须先配置 `fixed` 或 `lease` 发号，否则生产启动会拒绝。

编辑 `/srv/sandadmin/config/env`，至少核对：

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
- `/srv/sandadmin/runtime` 归运行账号可写，并单独持久化备份其中的上传文件；
- `/srv/sandadmin/config/env` 只允许运行账号和部署管理组读取，权限建议 `0640`；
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

`proxy_pass` 末尾不能多写 `/`。上传与私有附件只允许走 `/api/admin/v1/files/{file_id}/download` 的后端鉴权下载；不要新增 `/uploads/` 或任何指向 `server/runtime/files` 的公开 `alias`。从旧配置升级时，必须先删除原有的 `/uploads/` `location`/`alias` 并 reload Nginx；保留它会让私有附件绕过登录直接暴露。确有公开静态资源时，把它们放到发行包 `server/public` 或独立的公开静态目录，绝不放在私有上传目录里。

检查并加载：

```bash
sudo nginx -t
sudo systemctl reload nginx
```

`/srv/sandadmin/config/env` 中的 `SAND_SITE_ORIGIN` 必须与浏览器最终地址完全一致，例如 `https://admin.example.com`，末尾不带 `/`。同机 Nginx 时，`SAND_TRUSTED_PROXIES` 填 `127.0.0.1/32`；有 CDN 或负载均衡时只填真实代理地址段。

宝塔部署同理，使用 [deploy/baota-sandadmin.conf](deploy/baota-sandadmin.conf)，但静态根仍然是 `server/public`。

## 6. Docker 生产参考编排

仓库提供 [../docker-compose.prod.yml](../docker-compose.prod.yml) 与 [../docker/prod/Dockerfile](../docker/prod/Dockerfile)。它不是一键公开暴露的玩具环境，而是生产参考模板，特点是：

- 首次安装是一次性 CLI 容器，不启动网页安装入口，不会把网页安装令牌留在容器日志；
- 正式 `sandadmin` 容器用只读 rootfs，发行包整树以 `:ro` 挂载；
- `server/runtime` 与 `.env` 都从制品外持久位置挂载，升级切换 `current` 不丢状态；
- PostgreSQL 17、PostgreSQL 15、MySQL 8.4 是三个互斥 profile，只能选一个；
- 内置数据库 profile 自动生成本部署专用 CA 和服务端证书，应用固定用 `verify-full` 连接；
- 每个服务都强制 `json-file` 日志 `max-size: "50m"`、`max-file: "5"`；
- MySQL 服务内置 `require_secure_transport=ON`、`binlog_expire_logs_seconds=604800` 与 `max_binlog_size=100M`；首装与初始管理员创建链路固定使用 `verify-full` TLS。

### 6.1 准备变量和目录

在编排文件所在目录先创建只有 owner 可读写的本地 `.env.compose`（不要提交、不要外发），再写入变量：

```bash
(umask 077; touch .env.compose)
chmod 0600 .env.compose
```

下面是 PostgreSQL 17 例子：

```dotenv
SANDADMIN_RELEASE_DIR=/opt/sandadmin/current
SANDADMIN_RUNTIME_DIR=/srv/sandadmin/runtime
SANDADMIN_ENV_FILE=/srv/sandadmin/config/env
SAND_DB_TLS_DIR=/srv/sandadmin/db-tls
SAND_IDGEN_WITNESS_TLS_DIR=/srv/sandadmin/idgen-witness
SAND_DB_TYPE=pgsql
SAND_DB_HOST=postgres17
SAND_DB_PORT=5432
SAND_DB_NAME=sandadmin
SAND_DB_USER=sandadmin
SAND_DB_PASSWORD=换成数据库强密码
SAND_DB_ROOT_PASSWORD=只在用 MySQL profile 时换成 root 强密码
SAND_ADMIN_USERNAME=admin
SAND_ADMIN_PHONE=13900001111
SAND_ADMIN_NICKNAME=系统管理员
SAND_ADMIN_PASSWORD=换成管理员强密码
```

用 PostgreSQL 15 时把 `SAND_DB_HOST` 改成 `postgres15`；用 MySQL 8.4 时改成 `SAND_DB_TYPE=mysql`、`SAND_DB_HOST=mysql84`、`SAND_DB_PORT=3306`。

`.env.compose` 含有数据库和管理员口令，创建后立刻收成只有 owner 可读写；口令必须原样填写，安装链路不会也不能替你裁剪首尾空白，但空值和纯空白口令会被拒绝：

```bash
chmod 0600 .env.compose
ls -l .env.compose   # 必须是 -rw-------
```

准备目录。`33:33` 是 Debian PHP 镜像里的 `www-data`；安装器需要在首次安装窗口原子写入 `server/.env` 和 `server/runtime`。注意 `/opt/sandadmin/current/` 末尾的 `/` 不能省，它用来穿过 `current` 符号链接整理真实发行目录：

```bash
sudo mkdir -p /opt/sandadmin/current/server/runtime \
  /srv/sandadmin/runtime /srv/sandadmin/config /srv/sandadmin/db-tls
sudo install -m 0640 -o root -g 33 /dev/null /srv/sandadmin/config/env
sudo chown -R 33:33 /opt/sandadmin/current/ /srv/sandadmin/runtime
```

`/opt/sandadmin/current/server/runtime` 必须先作为空挂载点存在；Docker 不能在只读制品树里自动补这个目录，少了它正式容器会启动失败。同理，正式容器用的 `.env` 文件挂载也要求制品内有一个空 `.env` 挂载点；首次安装后按下面步骤清出这个挂载点。

使用外部数据库时，不要使用 compose 自动生成的内置数据库证书；把外部数据库 CA 放到：

```text
/srv/sandadmin/db-tls/app/ca.crt
```

这个 CA 必须能验证 `SAND_DB_HOST` 对应的服务端证书。内置 profile 则不用手工放证书，编排会生成只覆盖 `postgres17`、`postgres15`、`mysql84` 三个服务名的本地证书。

独立发号见证的 mTLS 凭据也必须提前放到制品外，compose 会把它只读挂到容器内 `/run/idgen-witness`：

```bash
sudo install -d -m 0750 -o root -g 33 /srv/sandadmin/idgen-witness
sudo install -m 0640 -o root -g 33 \
  /path/to/witness-ca.crt \
  /srv/sandadmin/idgen-witness/ca.crt
sudo install -m 0640 -o root -g 33 \
  /path/to/witness-client.crt \
  /srv/sandadmin/idgen-witness/client.crt
sudo install -m 0640 -o root -g 33 \
  /path/to/witness-client.key \
  /srv/sandadmin/idgen-witness/client.key
```

容器内应用只读这三个文件；宿主机私钥不向组外或其他用户开放。未设置 `SAND_IDGEN_WITNESS_TLS_DIR` 时 compose 默认使用 `/srv/sandadmin/idgen-witness`，这样数据库 profile 与一次性安装容器不会被应用容器变量挡住；改路径时必须指到制品外的持久目录，不能指到制品内或临时目录。

### 6.2 选择一种数据库并启动

PostgreSQL 17：

```bash
docker compose --env-file .env.compose -f docker-compose.prod.yml --profile pgsql17 up -d --wait postgres17
```

PostgreSQL 15：

```bash
docker compose --env-file .env.compose -f docker-compose.prod.yml --profile pgsql15 up -d --wait postgres15
```

MySQL 8.4：

```bash
docker compose --env-file .env.compose -f docker-compose.prod.yml --profile mysql84 up -d --wait mysql84
```

这三个数据库不要同时启动。已有外部数据库时跳过这一步，编排只启动应用。第一次启动内置数据库时，`sandadmin-db-tls-init` 会先一次性生成证书并退出，数据库随后才启动。`--wait` 会等数据库容器健康检查通过；MySQL 健康检查用 `MYSQL_PWD` 环境变量做真实 `SELECT 1`，口令不进客户端命令行。即使不使用 `--wait`，首装容器也会用同一账号和 `verify-full` TLS 反复完成真实 `SELECT 1` 后才执行安装，普通连接失败最多重试 110 秒；即使数据库驱动卡住，外层硬超时也会保证从首装探测开始最多等待 120 秒。错误 CA、证书主机名不匹配或口令错误都会安全失败，不会退回明文连接。

### 6.3 首次安装

```bash
docker compose --env-file .env.compose -f docker-compose.prod.yml build sandadmin-setup
docker compose --env-file .env.compose -f docker-compose.prod.yml --profile setup run --rm sandadmin-setup
```

安装容器执行完会自动退出并删除，不会留下网页安装令牌或初始密码在容器日志里。看到安装失败时先修数据库、TLS 或密码配置，不要并发重复安装。

安装窗口结束后，把制品里的 `.env` 复制成外部主文件，再把制品内副本清空为空挂载点，最后把制品树从安装期的 `33:33` 收回 root：

```bash
sudo install -m 0640 -o root -g 33 \
  /opt/sandadmin/current/server/.env \
  /srv/sandadmin/config/env
sudo install -m 0640 -o root -g 33 /dev/null /opt/sandadmin/current/server/.env
sudo chown -R root:root /opt/sandadmin/current/
sudo chown -R 33:33 /srv/sandadmin/runtime
```

首装成功后，安装专用管理员口令已经完成使命，立刻从 `.env.compose` 删除所有 `SAND_ADMIN_*` 初始化项，避免管理员口令长期躺在这份编排变量文件里；文件权限仍必须是 `0600`：

```bash
sed -i '/^SAND_ADMIN_/d' .env.compose
chmod 0600 .env.compose
```

MySQL 的 `SAND_DB_ROOT_PASSWORD` 只在第一次初始化空数据卷时使用，首装成功后也是无需保留的临时凭据，可一并删除；以后要重建空数据卷时再临时写回。使用内置 MySQL 时，`SAND_DB_PASSWORD` 仍被健康检查用来做真实 `SELECT 1`，不能直接清空；使用 PostgreSQL 或外部数据库时，`SAND_DB_PASSWORD` 在首装后也不是应用运行输入（应用读取 `/srv/sandadmin/config/env`），可以删除。无论删除哪些临时项，仍需要保留数据库口令的场景只许把它放在这份 `0600` 文件里，不能写进命令行、脚本日志或截图。

```bash
sed -i '/^SAND_DB_ROOT_PASSWORD=/d' .env.compose
chmod 0600 .env.compose
```

编辑 `/srv/sandadmin/config/env`，按第 4.4 节改好生产值，再启动正式容器。Docker 编排里的发号见证文件路径固定是容器内路径：

```dotenv
SAND_IDGEN_WITNESS_CA=/run/idgen-witness/ca.crt
SAND_IDGEN_WITNESS_CERT=/run/idgen-witness/client.crt
SAND_IDGEN_WITNESS_KEY=/run/idgen-witness/client.key
```

**Docker 例外**：容器内不能把 `SANDADMIN_SERVER_LISTEN` 写成 `127.0.0.1`，否则宿主机端口转发进不来；删掉这一行使用默认 `0.0.0.0`，或明确写成 `http://0.0.0.0:8791`。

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

容器 stdout 上限不是应用持久日志的替代品。当前默认配置同时给应用文件日志加硬容量阀：`webman.log` 与 `security.log` 每个滚动文件 2 MiB，滚动文件总数分别为 184/185 个（含活动文件），两路合计约 738 MiB 封顶；守护进程模式的 `stdout.log` 由应用内 `log_retention` 进程每秒修剪到 50 MiB 以内，`workerman.log` 由 Workerman 内置默认上限截断到约 10 MiB。异常洪峰下容量阀优先保护磁盘；要长期完整保留审计证据，必须同时接外置日志平台或独立日志卷监控。

检查配置不启动容器：

```bash
docker compose --env-file .env.compose -f docker-compose.prod.yml config --quiet
```

## 7. 宿主机日志容量基线

应用默认配置已经带两层保护：`webman.log` 与 `security.log` 使用有界大小滚动，`stdout.log` 由 `log_retention` 进程每秒修剪，`workerman.log` 由 Workerman 内置默认上限限制在约 10 MiB。宿主机部署仍必须保留 logrotate 作为独立兜底，防止应用进程异常退出后旧文件继续占盘或人为改动配置。

复制 [deploy/logrotate-sandadmin.conf](deploy/logrotate-sandadmin.conf) 到 `/etc/logrotate.d/sandadmin`，改项目路径和运行用户。核心策略：

- `daily` 且 `maxsize 50M`；
- `rotate 5`；
- `copytruncate`，不要求重启 Webman；
- 不接管应用已按日期轮转、按大小分段和 retention 清理的 `webman-*.log`、`security-*.log`，避免双重轮转。

手工验证语法：

```bash
sudo logrotate -d /etc/logrotate.d/sandadmin
```

再检查磁盘：

```bash
df -h
sudo du -sh /srv/sandadmin/runtime/logs
```

## 8. 升级、备份与回退

1. 升级前确认数据库备份或快照可用；拿不到恢复点就不迁移。
2. 停流量或进入维护窗口。
3. 解压新版制品。宿主机部署先收回属主，再把外部状态和配置接进新版：

   ```bash
   sudo tar -xzf sandadmin-<新版本>.tar.gz -C /opt/sandadmin/releases --no-same-owner
   new=/opt/sandadmin/releases/sandadmin-<新版本>
   sudo chown -R root:root "$new"
   sudo rm -rf "$new/server/runtime"
   sudo ln -s /srv/sandadmin/runtime "$new/server/runtime"
   sudo ln -sfn /srv/sandadmin/config/env "$new/server/.env"
   ```

   Docker 部署不用建这两个符号链接；编排会直接挂载 `/srv/sandadmin/runtime` 和 `/srv/sandadmin/config/env`。但新版制品里仍要先创建空目录与空文件两个挂载点：

   ```bash
   sudo mkdir -p /opt/sandadmin/releases/sandadmin-<新版本>/server/runtime
   sudo install -m 0640 -o root -g 33 /dev/null \
     /opt/sandadmin/releases/sandadmin-<新版本>/server/.env
   ```

4. 切换 `current` 符号链接：

   ```bash
   sudo ln -sfn /opt/sandadmin/releases/sandadmin-<新版本> /opt/sandadmin/current
   ```

5. 迁移只走仓库声明的 CLI 入口；不要在网页终端或手工 SQL 里迁移生产库。
6. 重启宿主机服务或 Docker 应用容器后，先查 `/health/live`、`/health/ready`，再按普通用户视角验收登录、核心菜单、表单保存、上传/下载、流式输出、退出登录。
7. 生产回退 = 切回上一版制品并按需恢复备份；不要把迁移回退脚本当常规生产回滚手段。
8. 旧版本目录至少保留上一版；确认新版本稳定后再按保留策略清理。

因为 `.env`、`runtime`、上传文件和安装锁都在 `/srv/sandadmin/` 下，切换 `current` 本身不会把生产状态留在旧制品里。不要在未停机复制的情况下手工搬运行中的 `runtime`。

## 9. 上线前核对清单

- [ ] 数据库是 PostgreSQL 15/17 或 MySQL 8.4，库为空或有明确备份；
- [ ] 数据库 TLS 是 `verify-full`，证书主机名与连接主机一致；
- [ ] MySQL 已确认 `binlog_expire_logs_seconds` 与 `max_binlog_size`；
- [ ] `server/public/index.html` 存在，Nginx `root` 指向 `server/public`；
- [ ] `/api/` 反代到 `127.0.0.1:8791`，`proxy_pass` 末尾没有 `/`；
- [ ] `.env` 主文件是 `APP_ENV=production`、`APP_DEBUG=false`，端口 `8791`，站点源无尾斜杠；
- [ ] 生产 `fixed` 或 `lease` 发号配置完整，未使用 standalone；witness mTLS 三个文件在制品外并只读挂入应用容器；
- [ ] 制品源码和插件目录对运行账号只读；只有 `/srv/sandadmin/runtime` 可写；
- [ ] `.env`、上传文件和安装锁都在制品外，切换 `current` 不会丢状态；
- [ ] Docker 每个服务都有 50m×5 stdout 日志上限，应用持久日志大小滚动保护未删除；宿主机 logrotate 已生效；
- [ ] `server/runtime/files` 没有任何公开 Nginx alias，附件只经 `/api/` 鉴权下载；
- [ ] 安装容器未常驻，网页安装入口未暴露，临时截图、日志、测试报告和 `output/` 已清理；
- [ ] 普通用户视角全站验收完成。
