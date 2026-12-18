# SandAdmin 极简安装

目标：最少操作、最少修改、最大效果。不要先读一堆概念，按下面 4 步做即可。

## 0. 准备

- PHP 8.4+（含 pdo_pgsql 或 pdo_mysql）与 Composer；
- PostgreSQL 15+（推荐，示例按它写）或 MySQL 8.4 LTS+；
- 一个已经创建好的空数据库和最小权限账号；
- 从源码构建前端时：Node.js 24+ 与 pnpm；发行包已带 `admin-web/dist` 时不需要；
- 不要为了安装擅自启动独立 MySQL/PostgreSQL 容器。

先建好数据库。示例：

```sql
CREATE USER sandadmin WITH PASSWORD '换成强密码';
CREATE DATABASE sandadmin OWNER sandadmin;
```

## 1. 解压或拉代码

源码：

```bash
git clone https://github.com/supdger/sandadmin.git
cd sandadmin
cd server && composer install --no-dev --optimize-autoloader
cd ../admin-web && pnpm install --frozen-lockfile && pnpm build
cd ..
```

发行 zip：解压后进入目录即可；如果里面已带 `server/vendor/` 和 `admin-web/dist/`，依赖安装与前端构建都跳过。

## 2. 填 `.env`

```bash
cd server
cp .env.example .env
```

最少改这几项：

```env
DB_HOST = 127.0.0.1
DB_PORT = 5432
DB_NAME = sandadmin
DB_USER = sandadmin
DB_PASSWORD = 换成数据库密码
SANDADMIN_SERVER_PORT = 8791
SAND_SITE_ORIGIN = http://127.0.0.1:8791
```

用域名访问时，`SAND_SITE_ORIGIN` 必须写最终地址，例如 `https://admin.example.com`，末尾不要带 `/`。真实 `.env` 不要提交、不要截图、不要贴进日志。

## 3. 初始化管理员与迁移

在 `server/` 下执行：

```bash
export SAND_DB_PASSWORD='换成数据库密码'
export SAND_ADMIN_PASSWORD='换成至少12位管理员密码'
php plugin/sandadmin/bin/sand install --force --confirm=INSTALL \
  --host=127.0.0.1 --port=5432 --database=sandadmin --user=sandadmin \
  --data=pure --base=.
php plugin/sandadmin/bin/sand migrate --base=.
```

说明：

- `--force` 在这里只用于允许安装器接管你刚填好的 `.env`；已有自定义值会保留，目标库仍必须是空库。
- 不写 `SAND_ADMIN_PASSWORD` 时，安装命令会生成一次初始管理员密码并只打印到当前终端。
- MySQL 部署把 `.env` 改成 `DB_TYPE=mysql`、`DB_PORT=3306` 等对应值，安装参数也换成 MySQL 连接；执行前先用 `php plugin/sandadmin/bin/sand install --help` 核对当前发行版参数。

## 4. 启动访问

```bash
php start.php start -d
```

打开 `http://127.0.0.1:8791` 或你的域名，用管理员账号登录（未改用户名时默认 `admin`）。

常用命令：

```bash
php start.php status   # 看状态
php start.php stop     # 停止
php start.php reload   # 重载
```

## 最早上线检查

- 能打开登录页，且登录后左侧菜单正常；
- 能打开至少一个列表页、一个表单页并保存；
- 能上传和下载一个允许类型的文件；
- 有流式输出页面时，内容是逐步出现，不是等很久一次性出现；
- 退出登录后再访问后台会回到登录页；
- 服务器上没有遗留临时截图、安装日志、测试报告或 `output/`。

## 反向代理

正式上线不要让用户直接访问 8791。用 Nginx 或宝塔终止 HTTPS，把静态页面交给 `admin-web/dist`，把 `/api/` 转发到 `127.0.0.1:8791`。直接复制 [deploy/README.md](deploy/README.md) 里的模板。
