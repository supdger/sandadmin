Mac：已完整备份并两轮尝试纯 Cloudflare/Google DoH；均导致 Mihomo 内部 DNS/代理链路失败，已按硬约束从备份回滚并重载恢复（reload HTTP 204，service generation 45）。
Pixel 8 Pro：`adb devices` 无任何在线/授权设备，未修改手机文件、未写入三份 YAML、未重启 FlClash；生成脚本只备份未变更且哈希一致。
备份：manifest 为 `/Users/supdger/agent-work/assistant/update-mac-pixel-doh-1216/backup-manifest-20261216-doh.json`；5 个备份文件 SHA256 与源文件记录一致，Mac 当前 4 个配置文件均已恢复为备份哈希。
修改态 7 项验收：整体未通过——第 1 项通过，第 2-4 项代理连接失败，第 5 项的阻断结果因全链路失败而不能计为有效通过，第 6 项 DNS 全超时，第 7 项未完成有效验收；因此已回滚。
回滚后基线复测：第 1-5、7 项恢复符合预期；第 6 项未出现中国/新加坡 DNS，但出现 `tw` 与 `us`，不满足严格“均为美国”，详见下文。

## 结论

本次未能把 Mac Clash Verge 永久切换为“仅 Cloudflare/Google 公共 DoH”。原因不是节点失效，也不是单纯 HTTP/3 问题：第二轮显式关闭 `prefer-h3` 后，Mihomo 内部 `/dns/query` 对 `cloudflare-dns.com`、`dns.google`、`www.baidu.com` 以及代理节点域名全部返回 `context deadline exceeded`。这说明当前网络下核心无法直连这组公共 DoH；继续强行使用该配置会导致节点域名无法解析、代理链路超时。

按任务硬约束，失败后已从 `.bak-20261216-doh` 备份回滚并恢复服务。未擅自加入国内 DNS 或其他未授权 DNS，因为这会偏离“纯公共 DoH”的要求。

## Mac 回滚恢复状态

- Clash Verge Service `/clash/start`：HTTP 200，code 0，generation 45。
- Mihomo `/configs` reload：HTTP 204。
- mixed-port：7897。
- `ISP前置` 当前节点：`🇺🇸11美国西集群-全网优化(hy2)`。
- `Claude专线` 当前节点：`Decodo-ISP-1`。
- 回滚后代理链路已恢复：`ipinfo.io` 与 Cloudflare trace 均显示 `31.105.246.127`。

## 重要冲突说明（不掩盖）

严格按“从备份回滚”恢复后，配置回到备份时的原始状态；该原始状态本身包含：

- 顶层 `ipv6: true`（但 `dns.ipv6: false`）；
- `fake-ip-filter` 中原有 3 条 `stun` 相关条目。

这与目标态硬约束“`ipv6: false`、fake-ip-filter 绝不能含 `stun.*`”冲突。由于目标 DNS 修改已实测导致代理不可用，本轮按更高优先级的失败回滚要求恢复了可工作的备份态，没有继续擅自做二次改造。

## Mac 修改态验收记录

| 项目 | 结果 | 证据/说明 |
| --- | --- | --- |
| 1. `https://www.baidu.com` | 通过 | HTTP 200 |
| 2. `https://ip.net.coffee/claude/` | 失败 | curl 35 / HTTP 000 |
| 3. `https://ipinfo.io/json` 应出 `31.105.246.127` | 失败 | curl 35 / HTTP 000 |
| 4. `https://www.cloudflare.com/cdn-cgi/trace` 应出 `31.105.246.127` | 失败 | curl 35 / HTTP 000 |
| 5. `https://1.1.1.1/cdn-cgi/trace` 应被拦截 | 无效/不能计通过 | curl 35 / HTTP 000，但此时所有代理连接均失败，无法证明是规则拦截 |
| 6. `d.ip.net.coffee` DNS 探测 | 失败 | 第二轮 Mihomo 内部 DNS 查询全部 `context deadline exceeded` |
| 7. `stun.l.google.com:19302` 被拦截 | 未完成有效验收 | 修改态代理/DNS 已整体失败，按硬约束先回滚 |

补充定位证据：Mihomo 节点延迟检查中 `Decodo-ISP-1`、`🇺🇸11美国西集群-全网优化(hy2)`、`🇺🇸12美国旧金山-专线(AnyTLS)` 均超时；第二轮 DNS 探测对公共 DoH 域名、百度和节点域名均超时。

## 回滚后 Mac 基线复测（证明恢复）

| 项目 | 结果 | 证据/说明 |
| --- | --- | --- |
| 1. `https://www.baidu.com` | 通过 | HTTP 200 |
| 2. `https://ip.net.coffee/claude/` | 通过 | HTTP 200 |
| 3. `https://ipinfo.io/json` | 通过 | `31.105.246.127`，New York City，US，`AS6079 RCN` |
| 4. `https://www.cloudflare.com/cdn-cgi/trace` | 通过 | HTTP 200，`ip=31.105.246.127` |
| 5. `https://1.1.1.1/cdn-cgi/trace` | 通过（按阻断预期） | HTTP 000，curl 35，连接被阻断 |
| 6. `d.ip.net.coffee` DNS 探测 | 部分符合但不满足严格口径 | 8 个 DNS 出口；国家/地区代码集合为 `tw`、`us`，未见 `cn`/`sg`，但不是“均为美国” |
| 7. `stun.l.google.com:19302` | 通过（按阻断预期） | RFC5389 Binding Request 3 秒无响应 |

回滚后证据 JSON：`/Users/supdger/agent-work/assistant/update-mac-pixel-doh-1216/final-rollback-test-evidence.json`。

## Pixel 8 Pro / FlClash 状态

- `adb devices` 输出为空列表，没有在线或已授权设备。
- 未创建 adb forward，未写入 `content://com.follow.clash.files/...` 三份文件，未重启 FlClash。
- `/Users/supdger/agent-work/assistant/update-pixel-flclash-brightdata-1215/generate_flclash_brightdata.py` 已备份为 `.bak-20261216-doh`，当前文件与备份 SHA256 一致，未变更。
- 因设备离线，手机端 7 项验收未执行；Always-on VPN 与 lockdown 状态无法核验。

## 备份清单

| 文件 | 备份 | SHA256 前缀 |
| --- | --- | --- |
| `dns_config.yaml` | `dns_config.yaml.bak-20261216-doh` | `0622223d8a48ff09` |
| `profiles/Script.js` | `profiles/Script.js.bak-20261216-doh` | `2ab0bdbc739a5e04` |
| `clash-verge.yaml` | `clash-verge.yaml.bak-20261216-doh` | `ae9ce423a9988c24` |
| `config.yaml` | `config.yaml.bak-20261216-doh` | `39b355ebef2c39f1` |
| `generate_flclash_brightdata.py` | `generate_flclash_brightdata.py.bak-20261216-doh` | `0d1d9a4554fec7b1` |

完整 manifest：`/Users/supdger/agent-work/assistant/update-mac-pixel-doh-1216/backup-manifest-20261216-doh.json`。

## 后续可选方向（需明确授权，未执行）

若仍要坚持“客户端看到的 nameserver/fallback 仅 Cloudflare/Google DoH”，技术上可能需要单独设计代理解析/bootstrap 链路，例如仅为代理服务器域名解析引入加密 bootstrap，或让公共 DoH 请求经代理出口绕行；这会引入新的信任与分流语义，不能 silently 视为当前“纯公共 DoH”要求的一部分，因此本轮未实施。

=== RUN COMPLETE ===
