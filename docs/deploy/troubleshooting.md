# 常见报错速查

先按顺序看三项：后端进程、端口、错误日志。

```bash
cd /var/www/sandadmin/current/server   # 宝塔通常是 /www/wwwroot/sandadmin/current/server
php start.php status
ss -ltnp | grep 8791
tail -n 80 runtime/logs/workerman.log
```

## 端口与进程

| 现象 | 先查 | 处理 |
| --- | --- | --- |
| 浏览器 502 Bad Gateway | `ss -ltnp \| grep 8791` 无结果 | 后端没启动或已退出；进 `current/server/` 执行 `php start.php start -d`，再看 `runtime/logs/workerman.log` |
| 启动提示端口占用 | `ss -ltnp \| grep 8791` | 已有进程占用；确认是否重复启动，或改 `.env` 的 `SANDADMIN_SERVER_PORT` 并同步改 Nginx |
| `php start.php status` 显示异常 | `runtime/webman.pid` 与真实进程不一致 | 先 `php start.php stop`，确认无残留进程后再启动；不要手工删 pid 当作修复 |
| 域名打开是 Nginx 默认页 | 当前域名没命中站点 `server_name` | 改站点域名，或把访问域名加入 `server_name` 后 `nginx -t && systemctl reload nginx` |

## 数据库

| 现象 | 先查 | 处理 |
| --- | --- | --- |
| 日志报连接 refused/timeout | `DB_HOST`、`DB_PORT`、安全组/防火墙 | 修正 `.env`，确认数据库服务允许后端机器连接 |
| 日志报认证失败 | `DB_USER`、`DB_PASSWORD` | 用同一个用户密码在服务器上试连；改准后重启 Webman |
| 安装时报已有表或非空库 | 目标库已有 SandAdmin/旧测试表 | 换空库，或明确备份后人工清理；不要在生产库上强行重装 |
| 迁移缺权限 | 数据库账号没有建表/改表权限 | 给迁移账号最小但足够的 DDL/DML 权限，再重跑声明的迁移命令 |
| `.env` 改了没生效 | Webman 是常驻进程 | 改 `.env` 后执行 `php start.php stop` 再 `php start.php start -d`，确保新环境被完整加载 |
| MySQL 数据目录增长很快 | `binlog_expire_logs_seconds`、复制/备份状态 | 按 [../deploy-production.md](../deploy-production.md) 配 7 天过期和单文件上限；不要直接手工删正在使用的 binlog |
| PostgreSQL WAL 增长很快 | 复制槽、归档失败、备份状态 | 处理失效复制槽和归档目标；不要手工删 `pg_wal` 文件 |

## 反向代理与请求头

| 现象 | 原因 | 处理 |
| --- | --- | --- |
| API 全部 404 | `proxy_pass` 末尾写了 `/`，把 `/api/` 前缀吃掉 | 改成 `proxy_pass http://127.0.0.1:8791;` |
| 登录/写操作提示 Origin 或 CSRF 异常 | `SAND_SITE_ORIGIN` 与浏览器地址不一致 | 让 scheme、host、端口完全一致；HTTPS 站点必须写 `https://域名`，末尾不带 `/` |
| 日志里客户端全是 `127.0.0.1` | 反代头缺失或 trusted proxies 未配 | Nginx 保留 `X-Forwarded-For` 并清空 `Forwarded`；`.env` 的 `SAND_TRUSTED_PROXIES` 只填真实代理 IP/CIDR |
| HTTPS 下仍被当 HTTP | 缺 `X-Forwarded-Proto` 或站点源写错 | 补反代头，修正 `SAND_SITE_ORIGIN` 后 reload |
| 上传大文件 413 | Nginx 或后端包体上限太小 | Nginx 用 `client_max_body_size 101m;`，并确认后端上传上限配置一致 |

## 页面、静态资源与上传

| 现象 | 原因 | 处理 |
| --- | --- | --- |
| 首页白屏 | `root` 没指到 `current/server/public`，或发行制品不完整 | 检查 `current/server/public/index.html` 是否存在；生产只重新安装发行制品，不在服务器构建前端 |
| 刷新子页面 404 | 没配 SPA 回退 | `location / { try_files $uri $uri/ /index.html; }` |
| `/assets/` 404 | `current/server/public` 不完整或路径指错 | 重新安装完整发行制品，不要只拷贝 `index.html` |
| 在生产包里找 `admin-web/dist` | 发行制品已把前端产物并入 `server/public` 并移除 `admin-web/dist` | 改用 `server/public`；只有源码构建时才有临时的 `admin-web/dist` |
| `/uploads/` 404 | 生产模板不再提供上传目录公开直出 | 这是预期行为；附件走 `/api/admin/v1/files/{file_id}/download`，由后端鉴权 |
| 上传文件能绕过登录直接访问 | 错误把 `server/runtime/files` 做了公开 alias | 立即删除该 alias 并 reload Nginx；上传目录不能公开暴露 |

## SSE 流式输出

| 现象 | 原因 | 处理 |
| --- | --- | --- |
| 内容最后一次性出现 | Nginx 缓冲或 gzip 未关 | `/api/` location 保留 `proxy_buffering off; proxy_cache off; gzip off;` |
| 一段时间后断流 | 代理读超时太短 | 模板给 `proxy_read_timeout 3600s;`；宝塔/CDN 外层超时也要同步放宽 |
| 直接访问 8791 正常、域名不正常 | 问题在 Nginx/CDN，不在后端 | 对照模板逐项检查，不要改后端业务代码绕 |

## 日志与磁盘

| 现象 | 先查 | 处理 |
| --- | --- | --- |
| `stdout.log` 或 `workerman.log` 很大 | logrotate 是否生效 | 用 `sudo logrotate -d /etc/logrotate.d/sandadmin` 验语法；模板见 [logrotate-sandadmin.conf](logrotate-sandadmin.conf) |
| Docker `json-file` 日志占满 `/var/lib/docker` | compose 是否保留 `max-size: "50m"`、`max-file: "5"` | 对照 [../../docker-compose.prod.yml](../../docker-compose.prod.yml) 补齐每个服务的 logging 上限 |
| 磁盘突然写满 | `df -h`、`du -sh server/runtime /var/lib/docker` | 先清临时文件并恢复轮转；不要直接删数据库数据目录、WAL 或正在写的日志 |

## 最后一遍人工验收

配置改完后必须真人用浏览器看：登录、核心菜单、列表、表单保存、上传/下载、流式输出、退出登录。`nginx -t` 通过只能说明配置能加载，不代表系统能用。
