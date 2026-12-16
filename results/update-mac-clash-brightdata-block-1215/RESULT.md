# Mac Clash Verge Bright Data 切换实测

修改摘要：已备份 `Script.js` 为 `Script.js.bak-20261215-brightdata`；仅给 `DECODO_1` 的 Bright Data 用户名追加 `-route_err-block`，`DECODO_2` 保持注释，`Claude专线` 仅含 `Decodo-ISP-1`，既有假节点过滤、CF/检测域名 UDP REJECT、分流规则和脚本内 IPv6 禁用逻辑均保留。
重载状态：`node --check` 通过；经 Mihomo unix socket `PUT /configs?force=true` 重载，HTTP 204，/version 复查正常；重载及实测日志监控 未见 error/fatal/panic 级日志，另有 warning 10 条。
出口实测：Cloudflare trace、speed meta、ipinfo 三处均返回同一美国出口 `31.105.246.127`（New York City / New York / US；Wookra, LLC），非新加坡机房、非狗狗节点；`ISP前置` 当前为 `🇭🇰1香港-专线(AnyTLS)`（alive=True，延迟 45ms），`Claude专线` 当前 `Decodo-ISP-1`。
Claude 实测：`https://claude.ai/` 完成 HTTPS 连接并返回 Cloudflare 反爬挑战页 HTTP 403（curl 无浏览器环境下的正常目标站响应）；活动连接链证实 `claude.ai` 命中 `[{"type": "HTTPS", "chains": ["Decodo-ISP-1", "Claude专线"], "rule": "DomainSuffix", "rulePayload": "claude.ai"}]`。
纯 IP 阻断：`https://1.1.1.1/cdn-cgi/trace` 返回 curl rc=35、HTTP 000、错误 `curl: (35) LibreSSL SSL_connect: SSL_ERROR_SYSCALL in connection to 1.1.1.1:443`，未拿到 1.1.1.1 trace 或新加坡机房 IP，判定 `-route_err-block` 已拦死。

## 核对细节

- 时间：2026-12-15 21:09:05
- 备份文件存在：`/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/profiles/Script.js.bak-20261215-brightdata`；大小与修改前一致（6644 bytes），未在本文记录任何账号或密码。
- Script.js 静态核对：`USERNAME_HAS_ROUTE_ERR_BLOCK=True`、`DECODO_2_ACTIVE=False`、`PROXIES_ONLY_DECODO1=True`、`GROUP_ONLY_DECODO1=True`、`IPV6_DISABLED=True`（脚本内）、CF UDP REJECT 与 `1.1.1.1/32` 分流规则均存在。
- 内核版本接口：`/version` healthy=True；`Decodo-ISP-1` 节点 alive=true，链式延迟 318ms。

## 实测记录

| 项目 | 结果 | 关键证据 |
| --- | --- | --- |
| `https://www.cloudflare.com/cdn-cgi/trace` | rc=0, HTTP 200 | `ip=31.105.246.127`, `loc=US`, `colo=BOS`, `tls=TLSv1.3` |
| `https://speed.cloudflare.com/meta`（带 Referer） | rc=0, HTTP 200 | `clientIp=31.105.246.127`, `country=US`, `region=New York`, `city=New York City`, `asOrganization=Wookra, LLC` |
| `https://ipinfo.io/json` | rc=0, HTTP 200 | `ip=31.105.246.127`, `country=US`, `region=New York`, `city=New York City`, `org=AS6079 RCN` |
| `https://claude.ai/` | rc=0, HTTP 403 | title=`Just a moment...`；连接链 `[{"type": "HTTPS", "chains": ["Decodo-ISP-1", "Claude专线"], "rule": "DomainSuffix", "rulePayload": "claude.ai"}]` |
| `https://1.1.1.1/cdn-cgi/trace` | rc=35, HTTP 000 | `curl: (35) LibreSSL SSL_connect: SSL_ERROR_SYSCALL in connection to 1.1.1.1:443`；无 trace body，未回落机房出口 |

## 判定

- 域名出口一致：True；非新加坡：True。
- `Claude专线` 单节点：True；`ISP前置` 香港节点：True。
- 纯 IP 阻断：True；内核重载/API 状态：True；监控期 error/fatal/panic 数：0。
- 未修改手机、brain6、sh-demo、pet_retail、进销存或 LuLu。

=== RUN COMPLETE ===
