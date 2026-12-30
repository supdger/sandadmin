# Docker 生产部署指南

本目录提供两套编排，二选一：

| 数据库 | 编排文件 | 适用 |
| --- | --- | --- |
| PostgreSQL 17 | `deploy/docker/docker-compose.pg.yml` | 推荐首装 |
| MySQL 8.4 | `deploy/docker/docker-compose.mysql.yml` | 已有 MySQL 运维体系 |

两套编排都包含：PHP 8.4 + Webman `8791`、Redis 缓存实例、Redis 会话/锁实例、Nginx 静态托管与 `/api/` 反代。数据库、Redis 和后端 `8791` 都不暴露宿主机端口；宿主机默认只把 Nginx 入口绑定到回环地址 `127.0.0.1:8080`，远程访问必须经 HTTPS 反向代理或受控内网。

后端镜像复用仓库发布剔除链：去掉测试、PHPStan、开发免登录和 mock 相关内容，并标记为编译制品；构建最后一步生成随镜像的签名装配，运行账号对它只读，装配缺失或被改动时后端拒绝启动。签名密钥每次构建现场生成、用完即删，只用来发现镜像内容被改动；要核验镜像来源，请看镜像摘要或镜像签名。前端构建同样先剔除 mock、测试与开发入口文案。

数据库在 Compose 私有网络内按本架构显式关闭 TLS（例外引用 `docker-compose-private-network`）；数据库或 Redis 端口都不暴露到宿主机。不要把数据库端口映射到公网。跨机房或跨主机数据库必须改为 `verify-full` 并配置 CA。

后端 `8791` 只在容器回环地址监听；编排内 Nginx 与后端共用网络命名空间并走 `127.0.0.1` 转发，其他容器和宿主机都不能直连后端。`init-env.sh` 会自动避开本机已有网段，为两套编排分别生成内网网段和网关；后端只信任编排内 Nginx、宿主机网关和显式登记的受控外层代理，登录限流能还原真实客户端，私网访客也不能伪造转发头。

## 已知阻塞：严格 production 还缺外部 witness

当前内核把 `APP_ENV=production` 定义为最严格生产模式：雪花 ID 发号必须接入一个独立的 witness 服务（可理解为“独立见证服务”，用来证明发号唯一、没有重复）。仓库现在没有这个外部服务，按本任务边界也不能改内核代码。

所以本交付包默认使用**单机开箱即用模式**：`APP_ENV=local`、`APP_DEBUG=false`、单实例、内置单机发号。它可以按本文方式部署、登录和使用；但不要把它标成内核意义上的严格 `production`。等外部 witness 服务落地后，再切换 `APP_ENV=production` 与 fixed/lease 发号配置。

## 1. 生成机密环境文件

在仓库根目录执行一次：

```bash
bash deploy/docker/init-env.sh
```

脚本会生成 `deploy/docker/.env`（权限 `0600`），里面只有本机随机密码、密钥和站点地址。不要提交、截图或外发。

公开访问前编辑它，把：

```dotenv
SAND_SITE_ORIGIN=https://admin.example.com
```

改成真实最终地址，无尾斜杠。改完后重新执行下面的 `up -d --build`，容器才会拿到新值。

## 2. PostgreSQL 17 部署

```bash
docker compose -f deploy/docker/docker-compose.pg.yml --env-file deploy/docker/.env up -d --build
docker compose -f deploy/docker/docker-compose.pg.yml --env-file deploy/docker/.env ps
```

`installer` 会先自动执行数据库迁移并创建初始管理员；看到 `server`、`web`、`postgres`、两个 Redis 都健康后，打开 `http://localhost:8080`。账号是 `admin`，初始密码在 `deploy/docker/.env` 的 `SAND_INSTALL_ADMIN_PASSWORD` 里，首次登录后立即修改。

## 3. MySQL 8.4 部署

```bash
docker compose -f deploy/docker/docker-compose.mysql.yml --env-file deploy/docker/.env up -d --build
docker compose -f deploy/docker/docker-compose.mysql.yml --env-file deploy/docker/.env ps
```

然后同样打开 `http://localhost:8080` 登录。

## 4. 带插件的镜像

默认镜像不含插件。要带插件时，先把插件目录放进 `server/plugin/<插件名>/`，再在 `deploy/docker/.env` 写：

```dotenv
SAND_ASSEMBLY_MANAGED_PLUGINS=<插件1,插件2>
```

然后重新执行 `up -d --build`。目录放了却没写进清单时，构建会直接报错。

## 5. 日常操作

以 PostgreSQL 为例；MySQL 把文件名换成 `docker-compose.mysql.yml`。

```bash
# 看日志
docker compose -f deploy/docker/docker-compose.pg.yml --env-file deploy/docker/.env logs -f server

# 重建并滚动更新
docker compose -f deploy/docker/docker-compose.pg.yml --env-file deploy/docker/.env up -d --build

# 停止
docker compose -f deploy/docker/docker-compose.pg.yml --env-file deploy/docker/.env down
```

`down` 不删除数据卷；不要在生产上加 `-v`，否则会删数据库和上传文件。

## 6. HTTPS

编排里的 Nginx 只提供容器内 HTTP 入口。生产推荐两种之一：

1. 外层已有负载均衡/CDN 终止 HTTPS 时，仍让它只连受控内网里的宿主机反向代理，再由该代理转发 `http://127.0.0.1:8080`；
2. 没有外层负载均衡/CDN 时，宿主机直接装一层 Nginx 终止 HTTPS，并反代 `http://127.0.0.1:8080`。

不要把明文 `8080` 改绑到 `0.0.0.0` 后直接暴露公网；它只应被本机反向代理或受控内网访问。

无论哪种，`SAND_SITE_ORIGIN` 都填用户浏览器里的最终 HTTPS 地址。

如果外层是独立负载均衡或 CDN，而不是同机宝塔/Nginx，还要把它连接编排入口时使用的精确出口地址写进 `deploy/docker/.env`：

```dotenv
SAND_DOCKER_EXTRA_TRUSTED_PROXIES=203.0.113.10/32
```

多个地址用英文逗号分隔。只填真实受控代理的地址，不要填 `0.0.0.0/0` 或整段私网；改完后重新 `up -d`。

## 7. 备份

至少备份：

- PostgreSQL 数据卷 `postgres-data` 或 MySQL 数据卷 `mysql-data`；
- `server-runtime`（上传文件和运行期文件）；
- `deploy/docker/.env` 的离线加密副本。

升级前先确认备份能恢复；拿不到恢复点就暂停升级。

## 常见坑

| 现象 | 原因 | 处理 |
| --- | --- | --- |
| 打开 8080 是 502 | 后端还没通过 `/health/ready` 或启动失败 | 看 `logs -f server` |
| 流式内容最后一次性出现 | 自己新增的反代开了缓冲 | 保留模板里的 `proxy_buffering off` 和 `gzip off` |
| 登录后掉线 | 多实例共用文件会话 | 使用编排内 Redis 会话；不要改回 file |
| 初始化后密钥丢失 | 容器被删且密钥只写在容器层 | 使用本指南生成的 `deploy/docker/.env` |
| 不知道初始密码 | 密码只在本机环境文件里 | 读取 `deploy/docker/.env` 的 `SAND_INSTALL_ADMIN_PASSWORD`，登录后立即修改 |
