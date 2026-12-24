# 宝塔 / Nginx 生产反代模板

生产部署以 `docs/install/bt-panel.md` 和 `docs/install/upgrade-rollback.md` 为准：服务器只安装已经剔除开发代码的发行制品，制品静态根是 `current/server/public`，后端 `8791` 只监听 `127.0.0.1`，公网入口只走 HTTPS 反代。完整生产步骤、只读源码边界、Docker 与日志防爆磁盘基线见 [../deploy-production.md](../deploy-production.md)。

原则只有一个：Nginx 管静态页面和 HTTPS，Webman 只管 API。

- 静态页面：发行制品 `current/server/public`
- API：`/api/` → `http://127.0.0.1:8791`
- 上传文件：一律走 `/api/` 下载并由后端鉴权；禁止把 `server/runtime/files` 公开静态直出

本目录两份模板与 `deploy/` 下的权威模板保持一致：

- 通用 Nginx：`deploy/nginx/sandadmin.conf`
- 宝塔面板：`deploy/bt-panel/nginx-bt.conf`

复制模板后只改域名、项目路径和证书路径。80 端口只用于证书续期和跳转 HTTPS，不能直接提供明文后台。

## 通用 Nginx

1. 按安装文档完成安装，确认后端已启动：

   ```bash
   cd /var/www/sandadmin/current/server
   php start.php start -d
   curl -sS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8791/health/live
   ```

2. 先备好 HTTPS 证书；模板按 Let's Encrypt 默认路径写，证书不在该路径就改成实际路径。用 certbot webroot 签发/续期时固定 `-w /var/www/certbot`；已有别的 webroot，就同步改模板里的 ACME `root`。用 `certbot --nginx` 或 DNS 验证时不改这一段。
3. 复制 [nginx-sandadmin.conf](nginx-sandadmin.conf) 到 Nginx 站点配置目录，只改三处：
   - `server_name admin.example.com` 改成你的域名；
   - `/var/www/sandadmin` 改成真实项目根目录；
   - `ssl_certificate` 与 `ssl_certificate_key` 改成真实证书文件。
4. 检查并重载：

   ```bash
   nginx -t
   systemctl reload nginx
   ```

5. 把 `.env` 主文件里的 `SAND_SITE_ORIGIN` 改成最终访问地址，例如 `https://admin.example.com`。Nginx 与 Webman 同机时，`SAND_TRUSTED_PROXIES` 填 `127.0.0.1/32`；有外层 CDN/负载均衡时只填真实代理地址段。然后按守护方式重载 Webman。

## 宝塔面板

1. 在宝塔创建 PHP 站点，域名填后台域名；不需要选择“一键部署”或另建运行目录。
2. 项目放在 `/www/wwwroot/sandadmin` 时，直接复制 [baota-sandadmin.conf](baota-sandadmin.conf)；路径不同就改 `root`。
3. 在宝塔「网站 → 设置 → 配置文件」里合并模板内容；若面板已经生成 443/server 块，就优先保留宝塔的 SSL 证书行，只合并本模板的 `root`、`client_max_body_size` 和各 `location` 块。
4. 在宝塔申请/开启 HTTPS 后，把 `.env` 主文件的 `SAND_SITE_ORIGIN` 改成 `https://你的域名`；同机宝塔反代时 `SAND_TRUSTED_PROXIES` 填 `127.0.0.1/32`。
5. 启动后端：

   ```bash
   cd /www/wwwroot/sandadmin/current/server
   php start.php start -d
   ```

6. 宝塔「计划任务」或进程守护工具可加一条守护命令；命令仍是 `php /www/wwwroot/sandadmin/current/server/start.php start -d`。已经运行时重复执行会提示进程存在，这不是错误。更推荐的 Linux 守护方式见 [../deploy-production.md](../deploy-production.md) 与 `deploy/systemd/` 的示例。

## 日志防爆磁盘

- 宿主机：复制 [logrotate-sandadmin.conf](logrotate-sandadmin.conf) 到 `/etc/logrotate.d/sandadmin`，按实际持久运行目录和运行用户调整。
- Docker：使用仓库根 [../../docker-compose.prod.yml](../../docker-compose.prod.yml)；每个容器必须保留 `max-size: "50m"`、`max-file: "5"`。
- MySQL：必须配置 `binlog_expire_logs_seconds` 与 `max_binlog_size`；示例编排已经内置。

## 模板里容易改错的点

| 项 | 正确写法 | 错误后果 |
| --- | --- | --- |
| API 反代 | `proxy_pass http://127.0.0.1:8791;` | 末尾多写 `/` 会把 `/api/` 前缀吃掉，接口 404 |
| SSE | `proxy_buffering off;` + `gzip off;` | 流式内容会卡住，最后一次性出现 |
| 前端路径 | `root .../current/server/public` | 指到 `admin-web/` 源码目录会白屏或暴露源码；发行制品里没有生产用的 `admin-web/dist` |
| 上传下载 | 只走 `/api/admin/v1/files/{file_id}/download` | 把 `server/runtime/files` 做公开 alias 会绕过下载鉴权，私有附件可能被匿名读取 |
| 转发头 | `Forwarded` 清空，`Host`、`X-Forwarded-For`、`X-Forwarded-Proto` 三行保留 | 客户端 IP、HTTPS、Origin 校验会异常；不清空 `Forwarded` 会让访客伪造 IP |

## 最少检查

```bash
curl -sS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8791/health/ready
nginx -t
systemctl reload nginx
```

同机反代时 `SAND_TRUSTED_PROXIES=127.0.0.1/32`；有外层 CDN/负载均衡时只填真实代理地址。改 `current/server/.env` 后按守护方式重载 Webman。

排错看 [troubleshooting.md](troubleshooting.md)。
