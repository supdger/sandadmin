Mac `-dns-remote` 重载：HTTP 204；`node --check` 通过；重载后稳定 10 秒 error/fatal=0（重载瞬间既有机场节点健康检查 error=16，非配置加载或 Bright Data 节点错误）。
Mac 实测出口：`31.105.246.127`（US / New York / AS6079 RCN），Cloudflare `loc=US`。
Mac DNS 出口：权威 DNS 观测以美国为主；2 轮合计 16 个 US、3 个 CA、1 个 SG，单像素 4 轮首个解析器均为 US，因此不能宣称 100% 同国；`-dns-remote` 未被 zone 拒绝，未回滚。
Pixel 同步：`adb=device`，已备份、生成、写入 FlClash 并重启；配置 hash 匹配，`VPN CONNECTED`，始终开启 VPN/lockdown 均开启。
Pixel 实测：出口 `31.105.246.127`（US）；手机侧 DNS 15 个观测中 14 个 US、1 个 CA。

## Mac 侧执行与核对

- 备份文件：`/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/profiles/Script.js.bak-20261215-dnsremote`。
- 备份核对：备份内 `DECODO_1` username 已含 `-route_err-block`、不含 `-dns-remote`；当前 `Script.js` 与备份的唯一差异就是 username 末尾新增一次 `-dns-remote`。
- 当前 `DECODO_1` 同时含有 `-route_err-block` 与 `-dns-remote`，`-dns-remote` 次数为 1；未在本文记录账号或密码。
- `node --check Script.js`：退出码 0。
- Mihomo unix socket `PUT /configs?force=true`：HTTP 204；`/version` 返回 `alpha-69c1631`。
- `Claude专线` 当前只含 `Decodo-ISP-1`；`Decodo-ISP-1` 为 HTTP 节点、`udp=false`、alive=true。
- 日志：重载监控窗出现 16 条 error，内容均为既有机场节点（日本/香港/新加坡/印尼/德国/墨西哥等）健康检查连接中断或超时；fatal=0、panic=0。重载完成后另行监听 10 秒，error=0、fatal=0、panic=0。严格按“重载全过程零 error”口径，本项不能完全算零；按“配置加载后稳定运行无 error/fatal”口径为通过。

## Mac 出口实测

| 项目 | 结果 | 证据 |
| --- | --- | --- |
| Cloudflare trace | HTTP 200 | `ip=31.105.246.127`、`loc=US`、`colo=BOS`、TLSv1.3 |
| ipinfo | HTTP 200 | `ip=31.105.246.127`、`country=US`、`region=New York`、`city=New York City`、`org=AS6079 RCN` |

## Mac DNS 出口实测（真实走 `127.0.0.1:7897`）

方法：使用 `ip.net.coffee` 的权威 DNS 检测。每轮访问随机 `d.ip.net.coffee` 子域，再读取该 token 的 `dns_servers` 并逐个查询 GeoIP。随机子域本身因 `-route_err-block` 返回 HTTP 502 或 TLS 截断，但权威 DNS 已记录到解析器；这不影响 DNS 观测。

### 两轮双像素探测合计

- 20 个 GeoIP 成功的观测：United States=16、Canada=3、Singapore=1。
- Singapore 观测：`172.217.44.23`（Google）。
- Canada 观测：`172.253.238.154`、`172.253.238.146`、`172.217.98.17`（均为 Google）。
- 其余为美国 Google/Cloudflare 解析器。

### 单像素四轮复核

- 4 轮的第一个解析器全部位于 United States。
- 后续重复查询中仍出现过 Canada 与 Singapore 的 Google 解析器：`172.217.44.28` 为 Singapore。
- 汇总本轮所有已解析 unique 观测：United States 33 个 IP、Canada 7 个 IP、Singapore 2 个 IP。完整清单保存在本任务目录 `mac_dns_probe.json`（权限 600）。

### Mac DNS 判定

- `-dns-remote` 没有被 Bright Data zone 拒绝：同一配置下 Cloudflare/ipinfo 均通过预期美国 ISP 出口成功返回。
- 不能诚实宣称“全部 DNS 出口均为美国”：权威 DNS 检测仍观察到少量 Canada/Singapore Google 解析器。
- 也未达到“DNS 出口仍全部在新加坡”的失败形态：首个解析器与绝大多数观测均为美国，未出现中国香港/中国大陆解析器。
- 因没有发生认证/配置报错，按任务约定未回滚；当前 Mac 仍保留 `-dns-remote`。

## Pixel 8 Pro / FlClash 同步

- `adb devices` 初始与写入时均为 `device`；中途曾短暂掉线，恢复后完成写入与验证。
- 使用 Mac 当前同一套 Bright Data 参数重新生成 YAML：84 个 proxies、10 个 groups、752 条 rules；`-route_err-block` 与 `-dns-remote` 均存在。
- 防泄漏核对：`ipv6=false`、`dns.ipv6=false`；保留 Android 包名分流（ChatGPT/Claude/Bard）、STUN/WebRTC UDP 拦截、浏览器 UDP REJECT、Cloudflare/IP 检测域名 UDP REJECT。
- 本地校验：PyYAML 语义解析通过；部署填充版 YAML 语义与原 YAML 完全一致；`verge-mihomo-alpha -t` 退出码 0；`verge-mihomo -t` 退出码 0。
- 写入前已备份以下手机文件到本任务目录 `pixel_backups/`（权限 600，含敏感代理配置，勿转发）：
  - `config_before_dnsremote.yaml`
  - `388965472965496832_before_dnsremote.yaml`
  - `388962935340273664_before_dnsremote.yaml`
- 部署文件 95000 bytes，SHA-256：`3221d616cb201e91ddc2486c3a77046fb52e4ee318b2ebbefd10b2bada389c64`。
- 已通过 FlClash FilesProvider 写入运行配置与两个现有 profile，三个文件回读 hash 均与部署文件完全一致。
- 已用 FlClash 快捷动作先 STOP 后 START；之后系统状态为 `VPN CONNECTED extra: VPN:com.follow.clash`。
- Android VPN 状态：`always_on_vpn_app=com.follow.clash`、`always_on_vpn_lockdown=1`、`VpnTransportInfo bypassable=false`。

## Pixel 出口与 DNS 实测

检测方式：临时 `adb forward tcp:18097 tcp:7897`，用 curl 显式走手机 FlClash mixed-port；检测后 forward 已移除。

| 项目 | 结果 |
| --- | --- |
| Cloudflare trace | HTTP 200，`ip=31.105.246.127`、`loc=US` |
| ipinfo | HTTP 200，`ip=31.105.246.127`、`country=US`、`region=New York`、`org=AS6079 RCN` |
| 手机侧权威 DNS | 15 个观测中 14 个 United States、1 个 Canada；无 Singapore |
| 手机侧 Canada 观测 | `172.217.45.22`（Google） |
| 手机运行配置 | 95000 bytes；hash 与部署文件一致；`-route_err-block` 与 `-dns-remote` 各 1 次 |

## 边界与保密

- 未修改 `brain6`、`sh-demo`、`pet_retail`、进销存或 LuLu。
- 未输出、未记录任何代理账号、密码或订阅 URL 明文；本文只记录出口 IP、公开检测域名、文件 hash 与运行状态。
- `pixel_backups/`、`mac_dns_probe.json`、`mihomo-reload.log` 均为本机私有证据文件；其中备份包含代理配置，不要提交或转发。

## 模型记录

- 主 Agent：`swe-2-1-high`；未使用任何收费模型或收费子代理。

=== RUN COMPLETE ===
