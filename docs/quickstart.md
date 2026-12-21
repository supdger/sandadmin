# 3 分钟跑起来

这条路是给第一次使用的人走的：只需要一个空数据库，不用手工改配置，不用自己生成密钥。

## 先准备

- PHP 8.4 或更新，已经带上 `pdo_pgsql` 或 `pdo_mysql`；
- Composer、Node.js 24+、pnpm；
- PostgreSQL 15+（推荐）或 MySQL 8.4+；
- 一个空数据库，以及它的地址、库名、账号和密码。

## 三条命令启动

```bash
git clone https://github.com/supdger/sandadmin.git && cd sandadmin
cd server && composer install --no-dev --optimize-autoloader && cd ../admin-web && pnpm install --frozen-lockfile && pnpm build
cd ../server && php start.php start -d
```

浏览器打开：

```text
http://127.0.0.1:8791
```

页面会自动进入安装向导。

## 在网页里完成安装

第一次启动时，终端会显示一串**一次性安装令牌**。把它粘贴到安装页即可；它只是防止别人抢先安装的一次性凭证，装完会自动删除，不是业务密钥。

然后按页面填写：

1. 数据库类型、地址、端口、库名、账号、密码；
2. 后台访问地址，本机默认就是 `http://127.0.0.1:8791`；
3. 第一个管理员账号、姓名、手机号和登录密码。

点「开始安装」后，系统会自动生成密钥、写入本机 `server/.env`、建表、创建管理员并锁住安装入口。不要手工复制 `.env.example`，也不要自己生成密钥。

安装完成后会进入登录页。用刚创建的管理员登录，能看到左侧菜单就说明安装成功。

## 停止和查看

```bash
cd server
php start.php stop     # 停止
php start.php status   # 查看状态
```

<details>
<summary>常见问题</summary>

**端口被占用**：先执行 `php start.php status` 看是否已经启动；确实是别的程序占用时，修改 `.env` 里的 `SANDADMIN_SERVER_PORT`，再用同一端口访问。

**数据库连不上**：先确认库已经建好、账号密码正确、数据库服务允许当前机器连接。网页里可以先点「测试连接」。

**MySQL 版本太低**：请使用 MySQL 8.4 或更新；MariaDB 不按 MySQL 支持。

**没有 Node.js 或 pnpm**：源码安装需要它构建页面；以后使用带 `admin-web/dist` 的发行包时不需要。

更多排错见 [deploy/troubleshooting.md](deploy/troubleshooting.md)。

</details>

## 下一步

- 正式上线按 [deploy/README.md](deploy/README.md) 使用 Nginx 或宝塔配置 HTTPS。
- 想看完整安装说明，读 [install.md](install.md)。
