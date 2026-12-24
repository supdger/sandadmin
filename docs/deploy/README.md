# 宝塔 / Nginx 生产部署模板

生产部署以 `docs/install/bt-panel.md` 和 `docs/install/upgrade-rollback.md` 为准：服务器只安装已经剔除开发代码的发行制品，制品静态根是 `current/server/public`，后端 `8791` 只监听 `127.0.0.1`，公网入口只走 HTTPS 反代。

本目录两份模板与 `deploy/` 下的权威模板保持一致：

- 通用 Nginx：`deploy/nginx/sandadmin.conf`
- 宝塔面板：`deploy/bt-panel/nginx-bt.conf`

复制模板后只改域名、项目路径和证书路径。80 端口只用于证书续期和跳转 HTTPS，不能直接提供明文后台。

## 最少检查

```bash
curl -sS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8791/health/ready
nginx -t
systemctl reload nginx
```

同机反代时 `SAND_TRUSTED_PROXIES=127.0.0.1/32`；有外层 CDN/负载均衡时只填真实代理地址。改 `current/server/.env` 后按守护方式重载 Webman。

排错看 [troubleshooting.md](troubleshooting.md)。
