## 任务：为 Mac Clash Verge 与 Pixel 8 Pro FlClash 的本地 DNS 精简升级为纯加密 DoH

### 硬性约束
- 只使用当前免费模型 `swe-2-1-high`，严禁调用任何收费模型或收费子代理。
- 绝不在 `RESULT.md`、日志或输出中打印 Bright Data 密码、订阅链接或任何凭据。
- 严禁照抄他人的个人 Cloudflare Gateway 地址（例如 `ck6obtef13.cloudflare-gateway.com`）。
- 必须保持 `ipv6: false` 与 `dns.ipv6: false`，严禁开启 IPv6。
- 必须保留现有 Bright Data `Decodo-ISP-1` 节点（含 `-route_err-block` 与 `-dns-remote`）、美国 `ISP前置`、全部 STUN 拦截规则，且 `fake-ip-filter` 中绝不能出现 `stun.*`。
- Pixel 8 Pro 必须保持 `mixed-port: 7890`（绝不能改成 `7897`！），必须同步写入三份文件（`config.yaml`、`388962935340273664.yaml`、`388965472965496832.yaml`）并核对 SHA256 一致，且保持 Always-on VPN 与 lockdown 开启。
- 任何修改前必须先完整备份原配置；如果修改后任意一项实测不通过，立刻从备份回滚并重载恢复！

### 修改内容（仅精简本地 Clash DNS 为纯加密公共 DoH）
- `default-nameserver`：保留最小引导 IP 用于解析 DoH 域名本身（`119.29.29.29`、`223.5.5.5`）。
- `nameserver`：去掉阿里、腾讯、百度等国内明文/传统 DNS，只留公共加密 DoH：
  - `https://cloudflare-dns.com/dns-query`
  - `https://dns.google/dns-query`
- `fallback`：统一为相同公共加密 DoH（`https://cloudflare-dns.com/dns-query`、`https://dns.google/dns-query`），`fallback-filter` 保持 `geoip: true`、`geoip-code: CN`。
- `fake-ip-filter`：保持极简局域网域名（如 `*.lan`、`*.local`、`localhost.ptlogin2.qq.com` 等必要项，绝不含 `stun.*`）。
- 其他代理节点、规则组、`ISP前置` 美国节点锁死、STUN REJECT、IPv6 关闭均保持不变。

### 目标文件
1. **Mac Clash Verge**
   - 目录：`/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/`
   - 检查 `dns_config.yaml`、`profiles/Script.js`、`clash-verge.yaml`，先备份（加 `.bak-20261216-doh`），按上述要求更新后触发 Mihomo 配置重载（验证 HTTP 204）并确认当前运行配置与 `ISP前置` 仍锁在美国节点。
2. **Pixel 8 Pro FlClash（adb 序列号 `39271FDJG002M7`）**
   - 先检查 `adb devices`：如果设备在线且已授权，更新 `/Users/supdger/agent-work/assistant/update-pixel-flclash-brightdata-1215/generate_flclash_brightdata.py`（先备份），生成新版 YAML（确保 `mixed-port: 7890`、纯 DoH、`ipv6: false`、无 `stun.*`、美国旧金山 AnyTLS 置前、保留 `-route_err-block` 与 `-dns-remote`），写入三份 `content://com.follow.clash.files/...` 文件并校验 SHA256 一致，重启 FlClash 并核对 VPN 与 lockdown 状态。
   - 如果手机当前未连线或 `unauthorized`，不要影响 Mac，如实记录手机状态即可。

### 全项实测验收（Mac 走本地代理端口、手机走 adb forward `127.0.0.1:7890`）
两端都必须逐项实测并把结果写入 `RESULT.md`（若任何一项失败则立刻回滚备份）：
1. `https://www.baidu.com` 返回 HTTP 200
2. `https://ip.net.coffee/claude/` 返回 HTTP 200
3. `https://ipinfo.io/json` 出口为 `31.105.246.127`（US / New York / AS6079）
4. `https://www.cloudflare.com/cdn-cgi/trace` 出口为 `31.105.246.127`
5. `https://1.1.1.1/cdn-cgi/trace` 被拦截（非 200 / 连接被阻断）
6. `d.ip.net.coffee` DNS 探测结果均为美国（无中国、无新加坡）
7. `stun.l.google.com:19302` 被拦截

### 输出要求
- 写出 `RESULT.md`，前 5 行汇总 Mac 与手机的修改状态、备份路径及 7 项实测结论。
- 末行精确写 `=== RUN COMPLETE ===`。
