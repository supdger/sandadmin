# 5 分钟开箱即用安装指南

目标：第一次安装只走一条推荐路。网页安装向导是标准路径；命令行只给自动化环境用。

## 你会得到什么

- 后端 Webman 服务监听 `8791`；
- 前端静态页面由 Nginx 或 Docker 托管；
- PostgreSQL 17（也支持 PostgreSQL 15）或 MySQL 8.4 任选一种；
- 密钥由安装器或部署脚本自动生成，不需要手工编密钥。

## 已知阻塞：严格 production 还缺外部 witness

当前内核把 `APP_ENV=production` 定义为最严格生产模式：雪花 ID 发号必须接入一个独立的 witness 服务（可理解为“独立见证服务”，用来证明发号唯一、没有重复）。仓库现在没有这个外部服务，按本任务边界也不能改内核代码。

所以本交付包默认使用**单机开箱即用模式**：`APP_ENV=local`、`APP_DEBUG=false`、单实例、内置单机发号。它可以按本文方式部署、登录和使用；但不要把它标成内核意义上的严格 `production`。等外部 witness 服务落地后，再切换 `APP_ENV=production` 与 fixed/lease 发号配置。

## 最快方式：Docker

先确认机器有 Docker 和 Docker Compose 插件，然后在仓库根目录执行：

```bash
bash deploy/docker/init-env.sh
docker compose -f deploy/docker/docker-compose.pg.yml --env-file deploy/docker/.env up -d --build
```

Compose 会先完成数据库迁移，并等后端 `/health/ready` 就绪后才启动 Nginx 入口。打开 `http://localhost:8080`，用账号 `admin` 登录；初始密码在 `deploy/docker/.env` 的 `SAND_INSTALL_ADMIN_PASSWORD` 里，首次登录后立即修改。公开访问时把 `deploy/docker/.env` 里的 `SAND_SITE_ORIGIN` 改成最终地址（例如 `https://admin.example.com`），重新执行同一个 `up -d --build`，并在前面接 HTTPS。

MySQL 8.4 改用：

```bash
docker compose -f deploy/docker/docker-compose.mysql.yml --env-file deploy/docker/.env up -d --build
```

完整说明见 [docker.md](docker.md)。

## 源码/发行包安装

准备：PHP 8.4+、Composer、PostgreSQL 15+ 或 MySQL 8.4+、一个空数据库。前端从源码构建时还需要 Node.js 24+ 与 pnpm；发行包已带 `server/public/index.html` 时不需要。

源码安装先把前端构建产物放进 Webman 静态根；发行包已完成这一步时跳过前端构建和复制命令：

```bash
cd admin-web
pnpm install --frozen-lockfile
pnpm build
cd ..
cp -R admin-web/dist/. server/public/

cd server
composer install --no-dev --optimize-autoloader
php start.php start -d
```

安装向导里有数据库密码和初始管理员密码，不能走公网 HTTP。远程服务器先在自己电脑执行并保持窗口开着：

```bash
ssh -L 8791:127.0.0.1:8791 用户名@服务器地址
```

然后浏览器打开 `http://127.0.0.1:8791/install`，按页面填写数据库、站点最终地址和初始管理员。向导会自动检查环境、生成密钥、写 `server/.env`、执行迁移并创建管理员。

## 正式访问姿势

`8791` 默认只监听 `127.0.0.1`，不要改成全接口监听，也不要把明文 `8080` 直接暴露给公网。推荐：

1. Nginx/宝塔托管 `server/public`；
2. `/api/` 反代到 `127.0.0.1:8791`；
3. HTTPS 在 Nginx/宝塔终止；
4. `server/.env` 的 `SAND_SITE_ORIGIN` 与浏览器最终地址完全一致。

通用 Linux 用 `deploy/nginx/sandadmin.conf`；宝塔用 [bt-panel.md](bt-panel.md)。

## 安装后 2 分钟检查

```bash
curl -sS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8791/health/live
curl -sS -o /dev/null -w '%{http_code}\n' http://127.0.0.1/
```

再按普通使用者打开后台：登录、进入一个菜单、打开一个表单并保存、退出登录。流式页面应逐步输出，不应长时间空白后一次性出现。

## 改配置后

Webman 是常驻进程。改 `server/.env` 后执行：

```bash
cd server
php start.php reload
```

仍异常时先 `php start.php stop`，确认端口释放后再 `php start.php start -d`。
