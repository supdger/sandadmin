# SandAdmin 安装详解

目标：最少操作、最少修改、最大效果。本机/内网试用以网页安装向导为标准路径；生产正式环境按 [deploy-production.md](deploy-production.md) 使用命令行安装，因为生产数据库 TLS 证书路径不经过网页向导，也不需要暴露 `/install`。

## 0. 准备

- PHP 8.4+（含 `pdo_pgsql` 或 `pdo_mysql`）与 Composer；
- PostgreSQL 15+（推荐，示例覆盖 15/17）或 MySQL 8.4 LTS；
- 一个已经创建好的空数据库和最小权限账号；
- 从源码构建前端时：Node.js 24+ 与 pnpm；发行 tar 包已带 `server/vendor/` 与 `server/public/` 前端产物，不需要 Node.js；
- 不为本地开发擅自启动独立 MySQL/PostgreSQL 容器；生产容器编排按 [../docker-compose.prod.yml](../docker-compose.prod.yml) 与生产手册执行。

PostgreSQL 示例：

```sql
CREATE USER sandadmin WITH PASSWORD '换成强密码';
CREATE DATABASE sandadmin OWNER sandadmin;
```

MySQL 示例：

```sql
CREATE DATABASE sandadmin CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;
CREATE USER 'sandadmin'@'%' IDENTIFIED BY '换成强密码';
GRANT ALL PRIVILEGES ON `sandadmin`.* TO 'sandadmin'@'%';
FLUSH PRIVILEGES;
```

## 1. 解压或拉代码

源码：

```bash
git clone https://github.com/supdger/sandadmin.git
cd sandadmin
cd server && composer install --no-dev --optimize-autoloader
cd ../admin-web && pnpm install --frozen-lockfile && pnpm build
cd .. && cp -R admin-web/dist/. server/public/
```

发行 tar 包：

```bash
tar -xzf sandadmin-<版本>.tar.gz
cd sandadmin-<版本>
```

发行包已经包含 `server/vendor/`；前端构建产物已经并入 `server/public/`。不要再找 `admin-web/dist`，也不要在生产包里重新跑 Composer 或 pnpm。

## 2. 启动后端

```bash
cd server
php start.php start -d
```

后端默认监听 `8791`。

## 3. 打开网页安装向导

浏览器打开：

```text
http://127.0.0.1:8791/install
```

按页面提示填三类信息：

1. 数据库类型、地址、端口、库名、账号、密码；本机或内网试用可保持默认明文本机连接；
2. 站点对外地址，例如 `http://127.0.0.1:8791` 或 `https://admin.example.com`；
3. 初始管理员账号、姓名和密码。

向导会自动完成：环境检查 → 生成密钥 → 写精简 `server/.env`（权限收紧）→ 执行迁移 → 创建管理员。不要手工复制 `.env.example` 后逐项照抄，也不要按示例命令手搓密钥。

远程服务器上不要把未完成的安装入口直接暴露公网；优先用 SSH 隧道：

```bash
ssh -L 8791:127.0.0.1:8791 <服务器登录名>@<服务器地址>
```

安装完成后，安装入口会关闭；之后打开 `http://127.0.0.1:8791` 或你的域名登录。

## 自动化与生产安装

适合脚本、CI、无人值守环境和正式生产：

```bash
cd server
php webman sand:doctor
php webman sand:install --help
```

按当前发行版的 `--help` 传参。密码不放命令行：数据库密码用 `SAND_INSTALL_DB_PASSWORD`，管理员密码用 `SAND_INSTALL_ADMIN_PASSWORD`；非交互执行加 `--no-interaction`，这两个密码都必须非空且不能全是空白。密码会逐字节透传，不会被裁剪，也不会打印到日志或终端。安装器会自动生成 `DB_CURSOR_HMAC_KEY` 和 `SAND_CRYPTO_KEY` 等密钥并写精简 `.env`。

MySQL 部署选择 `mysql` 类型和对应端口；生产 TLS 参数以 `--help` 输出为准。

## 常用命令

```bash
php start.php status   # 看状态
php start.php stop     # 停止
php start.php reload   # 重载
```

## `.env` 使用口径

`.env` 只放这台机器和其他环境不同的值：数据库/Redis、站点地址、端口、实例数、外部服务地址、TLS 路径和密钥。固定框架配置与业务默认值放 `config/`；密钥由安装器生成。真实 `.env` 不要提交、不要截图、不要贴进日志。

安装向导默认值适合单机开箱。把 `APP_ENV` 改成 `production` 前，必须按 [deploy-production.md](deploy-production.md) 补齐 `fixed` 或 `lease` 发号配置；standalone 不能用于生产。

## 最早上线检查

- 能打开登录页，且登录后左侧菜单正常；
- 能打开至少一个列表页、一个表单页并保存；
- 能上传和下载一个允许类型的文件；
- 有流式输出页面时，内容是逐步出现，不是等很久一次性出现；
- 退出登录后再访问后台会回到登录页；
- 服务器上没有遗留临时截图、安装日志、测试报告或 `output/`。

## 反向代理

正式上线不要让用户直接访问 8791。用 Nginx 或宝塔终止 HTTPS，把静态页面交给发行包的 `server/public`，把 `/api/` 转发到 `127.0.0.1:8791`。直接复制 [deploy/README.md](deploy/README.md) 里的模板；完整生产步骤看 [deploy-production.md](deploy-production.md)。
