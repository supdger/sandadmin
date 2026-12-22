# 宝塔面板部署指南

目标：宝塔只负责 PHP、数据库、Nginx 和 HTTPS；SandAdmin 仍按 Webman 常驻进程运行。不要用宝塔的“纯静态”思路直接覆盖后端。

约定项目路径：`/www/wwwroot/sandadmin`。路径不同就同步替换文档里的路径。

## 已知阻塞：严格 production 还缺外部 witness

当前内核把 `APP_ENV=production` 定义为最严格生产模式：雪花 ID 发号必须接入一个独立的 witness 服务（可理解为“独立见证服务”，用来证明发号唯一、没有重复）。仓库现在没有这个外部服务，按本任务边界也不能改内核代码。

所以本交付包默认使用**单机开箱即用模式**：`APP_ENV=local`、`APP_DEBUG=false`、单实例、内置单机发号。它可以按本文方式部署、登录和使用；但不要把它标成内核意义上的严格 `production`。等外部 witness 服务落地后，再切换 `APP_ENV=production` 与 fixed/lease 发号配置。

## 1. 建站点

1. 宝塔「网站 → 添加站点」；
2. 域名填后台域名，例如 `admin.example.com`；
3. PHP 版本选 8.4+；暂时不强制要求站点运行目录，因为最终由模板指定 `server/public`；
4. 不勾选“一键部署”，不安装第二个后台框架。

## 2. 检查 PHP 扩展

上传或拉取代码后执行：

```bash
cd /www/wwwroot/sandadmin
bash deploy/bt-panel/check-environment.sh
```

宝塔装了多个 PHP 时，用实际 8.4 路径检查：

```bash
PHP_BIN=/www/server/php/84/bin/php bash deploy/bt-panel/check-environment.sh
```

至少需要：`pdo`、`mbstring`、`fileinfo`、`pcntl`、`posix`、`gd`，以及 `pdo_pgsql` 或 `pdo_mysql` 之一。

## 3. 建数据库（二选一）

PostgreSQL 17（或 15+）：

```sql
CREATE USER sandadmin WITH PASSWORD '换成强密码';
CREATE DATABASE sandadmin OWNER sandadmin;
```

MySQL 8.4：

```sql
CREATE DATABASE sandadmin CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE USER 'sandadmin'@'%' IDENTIFIED BY '换成强密码';
GRANT ALL PRIVILEGES ON sandadmin.* TO 'sandadmin'@'%';
FLUSH PRIVILEGES;
```

数据库账号只给这一库权限；不要用 root 跑业务。

## 4. 安装依赖并构建前端

```bash
cd /www/wwwroot/sandadmin/server
composer install --no-dev --optimize-autoloader

cd /www/wwwroot/sandadmin/admin-web
pnpm install --frozen-lockfile
pnpm build

cd /www/wwwroot/sandadmin
cp -R admin-web/dist/. server/public/
```

发行包已带 `server/vendor` 或 `server/public/index.html` 时，对应步骤跳过。

## 5. 启动后端并完成网页安装

```bash
cd /www/wwwroot/sandadmin/server
php start.php start -d
curl -sS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8791/health/live
```

安装向导里有数据库密码和初始管理员密码，不能走公网 HTTP。先在自己电脑执行并保持窗口开着：

```bash
ssh -L 8791:127.0.0.1:8791 用户名@服务器地址
```

然后浏览器打开 `http://127.0.0.1:8791/install`，按向导填数据库、站点最终地址和初始管理员。向导自动生成密钥并写入 `server/.env`。

## 6. 配置宝塔反代和静态站点

1. 打开「网站 → 站点设置 → 配置文件」；
2. 合并 `deploy/bt-panel/nginx-bt.conf` 的内容；
3. 保留宝塔自动生成的证书配置行；不要删宝塔的 SSL 证书路径；
4. 只改 `server_name`、项目路径相关行；
5. 保存后在宝塔里重载 Nginx。

模板已经包含：

- `/api/` → `http://127.0.0.1:8791`；
- SSE 所需的 `proxy_buffering off`、`gzip off`；
- WebSocket 透传；
- 大文件上传 `client_max_body_size 101m`；
- 常用安全响应头；
- 前端路由回退到 `index.html`。

## 7. 配置进程守护（推荐 systemd）

```bash
sudo cp deploy/systemd/sandadmin.service /etc/systemd/system/sandadmin.service
```

编辑 `/etc/systemd/system/sandadmin.service`，把路径改成 `/www/wwwroot/sandadmin/server`，把 `User/Group` 改成真实运行用户（不要用 root）。配置仍统一读安装器生成的 `server/.env`，不要在 systemd 里复制第二份密钥。安装时手工进程可能留下 root 拥有的 `.env` 或 `runtime/`，先按同一个运行用户修正归属；下面以宝塔常见的 `www` 为例，改成你实际写的用户：

```bash
RUN_USER=www
RUN_GROUP=www
sudo chown "$RUN_USER:$RUN_GROUP" /www/wwwroot/sandadmin/server/.env
sudo chmod 600 /www/wwwroot/sandadmin/server/.env
sudo install -d -o "$RUN_USER" -g "$RUN_GROUP" /www/wwwroot/sandadmin/server/runtime
sudo chown -R "$RUN_USER:$RUN_GROUP" /www/wwwroot/sandadmin/server/runtime
```

再停掉刚才手工启动的进程，交给 systemd：

```bash
cd /www/wwwroot/sandadmin/server
php start.php stop
sudo systemctl daemon-reload
sudo systemctl enable --now sandadmin
systemctl status sandadmin --no-pager
```

以后改 `server/.env` 后用 `sudo systemctl reload sandadmin` 平滑重载。

如果坚持用宝塔进程守护或 supervisor，参考 `deploy/systemd/supervisor-sandadmin.conf`；一条机器只选一种守护方式，避免两个守护器互相抢进程。

## 8. 打开 HTTPS 并收尾

1. 宝塔「SSL」申请证书并强制 HTTPS；
2. 把 `server/.env` 的 `SAND_SITE_ORIGIN` 改成 `https://你的域名`；
3. 同机宝塔反代时 `SAND_TRUSTED_PROXIES=127.0.0.1/32`；
4. 执行：

```bash
cd /www/wwwroot/sandadmin/server
php start.php reload
```

## 常见坑排查

| 现象 | 最常见原因 | 处理 |
| --- | --- | --- |
| 502 Bad Gateway | Webman 没启动或 8791 被占用 | `php start.php status` 与 `ss -ltnp \| grep 8791` |
| 接口 404 | `proxy_pass` 末尾多写了 `/` | 改回 `proxy_pass http://127.0.0.1:8791;` |
| 流式输出卡住 | 反代没关缓冲 | 确认模板有 `proxy_buffering off` 和 `gzip off` |
| 页面白屏 | `root` 指到源码目录 | 改到 `server/public`；源码安装重新构建并复制前端，发行包确认 `index.html` 在其中 |
| 改 `.env` 没生效 | Webman 常驻进程未重载 | `php start.php reload` |
| 上传大文件失败 | Nginx 限制太小 | 保持 `client_max_body_size 101m` 或按后端上限同步调整 |
