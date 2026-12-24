# 宝塔面板部署指南

目标：宝塔只负责 PHP、数据库、Nginx 和 HTTPS；SandAdmin 按 Webman 常驻进程运行。生产服务器只安装已经剔除开发代码的发行制品，不在生产服务器上执行源码 checkout、PHP 依赖安装或前端构建。

约定部署根目录：`/www/wwwroot/sandadmin`。路径不同就同步替换文档里的路径。

## 严格 production 的前置说明

当前内核把 `APP_ENV=production` 定义为最严格生产模式：雪花 ID 发号必须接入一个独立 witness 服务。仓库还没有这个外部服务，所以本交付默认使用**单机开箱即用模式**：`APP_ENV=local`、`APP_DEBUG=false`、单实例、内置单机发号。它可以正常部署、登录和使用；等外部 witness 服务落地后再切严格 `production`。

## 1. 准备生产发行制品

优先下载已签核的 `sandadmin-<版本>.tar.gz`。没有现成制品时，在受控构建机执行：

```bash
bash tools/build-release.sh <版本> --package-trust-root <正式信任根.json>
```

构建脚本会导出干净源码、剔除开发登录/开发 MCP/演示路由、安装生产依赖、构建前端并做路由表检查。把生成的 `dist/sandadmin-<版本>.tar.gz` 上传到服务器。不要把这个构建过程搬到生产服务器上跑源码目录。

## 2. 建站点和检查 PHP

1. 宝塔「网站 → 添加站点」；
2. 域名填后台域名，例如 `admin.example.com`；
3. PHP 版本选 8.4+；
4. 不勾选“一键部署”，不安装第二个后台框架。

上传制品后检查 PHP：

```bash
cd /www/wwwroot
tar -xOf sandadmin-<版本>.tar.gz sandadmin-<版本>/deploy/bt-panel/check-environment.sh > check-environment.sh
PHP_BIN=/www/server/php/84/bin/php bash check-environment.sh
rm -f check-environment.sh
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

业务账号只给这一库权限，不能用 PostgreSQL 超级用户或 MySQL root 常驻跑业务。

## 4. 安装制品到版本化目录

```bash
cd /www/wwwroot
PKG=sandadmin-<版本>.tar.gz
TOP=sandadmin-<版本>
tar -xOf "$PKG" "$TOP/deploy/release-artifact.sh" > release-artifact.sh
PHP_BIN=/www/server/php/84/bin/php bash release-artifact.sh install "$PKG" /www/wwwroot/sandadmin
rm -f release-artifact.sh
```

安装后目录形状是：

```text
/www/wwwroot/sandadmin/
├── releases/sandadmin-<版本>/   # 只读制品内容
├── current → releases/sandadmin-<版本>
└── shared/runtime/              # 上传文件、安装锁和运行状态，升级时保留
```

把运行用户改成你实际使用的用户。下面以宝塔常见的 `www` 为例：

```bash
RUN_USER=www
RUN_GROUP=www
sudo chown -R "$RUN_USER:$RUN_GROUP" /www/wwwroot/sandadmin/releases /www/wwwroot/sandadmin/shared
```

## 5. 启动后端并完成网页安装

后端默认只监听 `127.0.0.1:8791`。安装向导里有数据库密码和初始管理员密码，不能暴露到公网。先启动后端：

```bash
cd /www/wwwroot/sandadmin/current/server
sudo -u www /www/server/php/84/bin/php start.php start -d
curl -sS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8791/health/live
```

在自己电脑执行并保持窗口开着：

```bash
ssh -L 8791:127.0.0.1:8791 用户名@服务器地址
```

浏览器打开 `http://127.0.0.1:8791/install`，按向导填数据库、站点最终地址和初始管理员。向导自动生成密钥并写入 `current/server/.env`；真实 `.env` 不能提交、截图或外发。

## 6. 配置宝塔反代和 HTTPS

1. 先在宝塔「SSL」申请证书；这一步仍用宝塔原有站点配置，证书没签发成功就不要合并 HTTPS 模板；
2. 证书签发成功后打开「网站 → 站点设置 → 配置文件」；
3. 合并 `deploy/bt-panel/nginx-bt.conf` 的内容；
4. 保留宝塔自动生成的证书配置行，不要删宝塔 SSL 证书路径；
5. 只改 `server_name` 和项目路径相关行；
6. 保存后在宝塔里重载 Nginx，再开启强制 HTTPS。

模板已经包含：`/api/` → `http://127.0.0.1:8791`、SSE 关闭缓冲、gzip 和缓存、WebSocket 透传、大文件上传、常用安全响应头、前端路由回退。公网入口只走宝塔 HTTPS；不要把 `8791` 或明文后台端口直接绑到 `0.0.0.0`。

把 `current/server/.env` 的 `SAND_SITE_ORIGIN` 改成 `https://你的域名`；同机宝塔反代时设置 `SAND_TRUSTED_PROXIES=127.0.0.1/32`。

## 7. 配置进程守护（推荐 systemd）

```bash
sudo cp /www/wwwroot/sandadmin/current/deploy/systemd/sandadmin.service /etc/systemd/system/sandadmin.service
```

编辑 `/etc/systemd/system/sandadmin.service`：把 `User/Group` 改成真实运行用户，把所有 `/opt/sandadmin/current/server` 改成 `/www/wwwroot/sandadmin/current/server`，需要时把 PHP 改成 `/www/server/php/84/bin/php`。配置仍统一读安装器生成的 `current/server/.env`，不要在 systemd 里复制第二份密钥。

停掉手工启动的进程，交给 systemd：

```bash
cd /www/wwwroot/sandadmin/current/server
sudo -u www /www/server/php/84/bin/php start.php stop
sudo systemctl daemon-reload
sudo systemctl enable --now sandadmin
systemctl status sandadmin --no-pager
curl -sS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8791/health/ready
```

以后改 `current/server/.env` 后执行 `sudo systemctl reload sandadmin`。不用 systemd 时，在 `current/server` 里执行 `php start.php reload`。如果坚持用宝塔进程守护或 supervisor，参考 `deploy/systemd/supervisor-sandadmin.conf`；一台机器只选一种守护方式。

## 常见坑排查

| 现象 | 最常见原因 | 处理 |
| --- | --- | --- |
| 502 Bad Gateway | Webman 没启动或 8791 被占用 | `systemctl status sandadmin` 与 `ss -ltnp \| grep 8791` |
| 接口 404 | `proxy_pass` 末尾多写了 `/` | 改回 `proxy_pass http://127.0.0.1:8791;` |
| 流式输出卡住 | 反代没关缓冲 | 确认模板有 `proxy_buffering off` 和 `gzip off` |
| 页面白屏 | `root` 指到旧源码目录 | 改到 `current/server/public` |
| 改 `.env` 没生效 | Webman 常驻进程未重载 | `sudo systemctl reload sandadmin` |
| 上传大文件失败 | Nginx 限制太小 | 保持 `client_max_body_size 101m` 或按后端上限同步调整 |
| 升级失败 | 迁移或 `/health/ready` 未通过 | 不要手启动新版，按升级文档安全重试 |
