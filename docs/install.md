# SandAdmin 极简安装

目标：最少操作、最少修改、最大效果。网页安装向导是标准路径；命令行只作自动化备选。

## 0. 准备

- PHP 8.4+（含 pdo_pgsql 或 pdo_mysql）与 Composer；
- PostgreSQL 15+（推荐，示例按它写）或 MySQL 8.4 LTS+；
- 一个已经创建好的空数据库和最小权限账号；
- 从源码构建前端时：Node.js 24+ 与 pnpm；发行包已带 `server/public/index.html` 时不需要；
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

发行 zip：解压后进入目录即可；如果里面已带 `server/vendor/` 和 `server/public/index.html`，依赖安装与前端构建都跳过。

## 2. 启动后端

```bash
cd server
php start.php start -d
```

## 3. 打开网页安装向导

浏览器打开：

```text
http://127.0.0.1:8791/install
```

按页面提示填三类信息：

1. 数据库类型、地址、端口、库名、账号、密码；生产或跨主机连接按页面提示选 TLS；
2. 站点对外地址，例如 `http://127.0.0.1:8791` 或 `https://admin.example.com`；
3. 初始管理员账号、姓名和密码。

向导会自动完成：环境检查 → 生成密钥 → 写精简 `server/.env`（权限收紧）→ 执行迁移 → 创建管理员。不要手工复制 `.env.example` 后逐项照抄，也不要按示例命令手搓密钥。

安装完成后，安装入口会关闭；之后打开 `http://127.0.0.1:8791` 或你的域名登录。

## 自动化安装（备选）

只适合脚本、CI 或无人值守环境：

```bash
cd server
php webman sand:doctor
php webman sand:install --help
```

按当前发行版的 `--help` 传参。密码不放命令行：数据库密码用 `SAND_INSTALL_DB_PASSWORD`，管理员密码用 `SAND_INSTALL_ADMIN_PASSWORD`；非交互执行加 `--no-interaction`。安装器会自动生成 `DB_CURSOR_HMAC_KEY` 和 `SAND_CRYPTO_KEY` 等密钥并写精简 `.env`。

MySQL 部署选择 `mysql` 类型和对应端口；生产 TLS 参数以 `--help` 输出为准。

## 常用命令

```bash
php start.php status   # 看状态
php start.php stop     # 停止
php start.php reload   # 重载
```

## `.env` 使用口径

`.env` 只放这台机器和其他环境不同的值：数据库/Redis、站点地址、端口、实例数、外部服务地址、TLS 路径和密钥。固定框架配置与业务默认值放 `config/`；密钥由安装器生成。真实 `.env` 不要提交、不要截图、不要贴进日志。

## 最早上线检查

- 能打开登录页，且登录后左侧菜单正常；
- 能打开至少一个列表页、一个表单页并保存；
- 能上传和下载一个允许类型的文件；
- 有流式输出页面时，内容是逐步出现，不是等很久一次性出现；
- 退出登录后再访问后台会回到登录页；
- 服务器上没有遗留临时截图、安装日志、测试报告或 `output/`。

## 开发验收：生产模式冒烟

只对一次性测试副本跑，不对真实生产数据库跑。测试副本需已按上面步骤完成网页安装，8791 后端正在运行；为让冒烟脚本用本机假模型上游验证 SSE，在测试副本的 `server/.env` 增加 `SAND_OUTBOUND_ALLOW_PRIVATE_HOSTS="127.0.0.1"` 后重启。这个值只用于隔离验收，正式部署不要加。

```bash
cd admin-web
PROD_SMOKE_ADMIN_PASSWORD='测试管理员密码' pnpm test:smoke:prod
```

脚本不起 Vite dev server、不开 MSW：真实点选验证码登录，巡检全部已注册页面，检查 8791 静态托管、SPA 直刷、SSE 响应头、5xx、浏览器报错和桌面/手机横向溢出。系统 Chromium 不在标准位置时，再设 `PLAYWRIGHT_CHROME_EXECUTABLE` 指向浏览器。

## 单端口与反向代理

普通单机、内网或先试用时，不做反向代理：后端 8791 已经直接托管 `server/public` 里的前端页面和 `/api/`。这就是最少操作路径。

要对公网提供 HTTPS 时，再用 Nginx 或宝塔终止证书，把静态页面交给 `server/public`，把 `/api/` 转发到 `127.0.0.1:8791`。直接复制 [deploy/README.md](deploy/README.md) 里的模板；SSE 的关闭缓冲配置已在模板里写好。
