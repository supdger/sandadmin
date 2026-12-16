1. 确切根因：新版只把 CF/检测域名指向 Claude专线，但没有拦截这些域名的 UDP/QUIC；Decodo-ISP-2 是 HTTP 节点不能承载 UDP，UDP 会跳过 Claude专线并命中订阅后面的 `cloudflare.com → 狗狗加速.com`；同时 `brd.superproxy.io` 对 `1.1.1.1` 这种纯 IP 目标实测为 superproxy bypass，不从 ISP 池出。
2. 修改处与备份：`Script.js` 第 47-49 行过滤流量/网址/套餐类假节点，第 59、72 行把两个 Decodo 节点 UDP 关闭，第 104-115 行新增 CF 与 IP 检测域名的 UDP REJECT；备份为 `/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/profiles/Script.js.bak-20261215`，另备份 `clash-verge.yaml.bak-20261215` 与 `profiles.yaml.bak-20261215`。
3. 修复前后实测：修复前 `www.cloudflare.com` 与 `ipinfo.io` 经 DECODO2 为 `31.105.246.127`，`1.1.1.1` 为 `45.77.36.152`（非 ISP 出口），且 Cloudflare UDP 连接链实际进入狗狗日本节点；修复后 `www.cloudflare.com`、`1.1.1.1`、`speed.cloudflare.com/meta`、`ipinfo.io` 全部为 `23.26.66.152`（AS3561，美国 ISP 段），`claude.ai` 连通并返回 HTTP 403 反爬页。
4. `DECODO_2` 状态：账号密码未改，仍在 `Claude专线` 中作为第二候选，Mihomo 测速正常（约 355ms）；为满足本次“CF 与 IP 检测统一为同一 ISP IP”的验收，当前主用固定为 `Decodo-ISP-1`，因为 DECODO2 上游对纯 IP 目标强制 superproxy bypass，这不是本地规则能改掉的。
5. 生效与报错：Mihomo 配置重载返回 204，`/rules` 已接受全部 716 条规则（含新增 UDP REJECT），Cloudflare UDP REJECT 规则实测命中，当前内核日志错误数为 0；修复后未出现新的 Clash Verge/Mihomo 报错。

## 诊断证据

- 当前 Clash Verge mixed-port：`7897`；Mihomo 经 Unix socket 控制，内核版本 `alpha-69c1631`。
- 修复前 `/connections` 抓到 Cloudflare UDP 连接：`rulePayload=cloudflare.com`，链为 `狗狗加速.com` 下属日本节点；同一时间 TCP 的 CF 连接链为 `Claude专线`。
- 对 DECODO2 上游的直连实验证明：`www.cloudflare.com` 会返回 ISP peer，但 `1.1.1.1` 返回的 `x-brd-ip` 是 `superproxy bypass`；加 `-route_err-block` 后纯 IP 目标直接 502 `Block direct route`，证明这是上游策略，不是 Clash 规则编写问题。
- 修复后 `/rules` 前 19 条包含新增 UDP REJECT，且 `AND udp + cloudflare.com` 的 hitCount 实测增加；当前活动 Cloudflare 连接链为 `Decodo-ISP-1 → Claude专线`，没有狗狗节点。
- `node --check` 与按真实订阅执行 `main(config, profileName)` 均成功；命名检查 `code --diff` / `notes --diff` 无 FAIL/WARN 输出。

## 最终实测摘要

| 项目 | 状态码 | 出口 |
| --- | ---: | --- |
| `https://www.cloudflare.com/cdn-cgi/trace` | 200 | `23.26.66.152` |
| `https://1.1.1.1/cdn-cgi/trace` | 200 | `23.26.66.152` |
| `https://speed.cloudflare.com/meta` | 200 | `23.26.66.152` |
| `https://ipinfo.io/json` | 200 | `23.26.66.152` |
| `https://claude.ai/` | 403 | 连通；403 是 Claude/Cloudflare 反爬响应，不是代理连接失败 |

备注：`speed.cloudflare.com/meta` 现在要求 `Referer: https://speed.cloudflare.com/`，这是 Cloudflare 本身的新要求；带该请求头后实测 200 且 `clientIp=23.26.66.152`。

## 后续注意

- 只改了 Mac 本机 Clash Verge 的脚本、生成的运行配置与本机分组选择；没有动手机、`brain6`、`sh-demo`、`pet_retail`、进销存或 LuLu。
- `ISP前置` 当前仍是老板原来选定的香港专线节点；脚本只是过滤掉流量/网址/套餐类假节点，避免以后误选。
- 如果老板以后一定要切到 `Decodo-ISP-2`：域名类网站可以走它的 ISP 池，但 `https://1.1.1.1/...` 这种纯 IP 地址会被 Bright Data 上游绕过 ISP 池；要保证所有检测页始终同一个 ISP IP，仍应使用 `Decodo-ISP-1` 作为主用。

=== RUN COMPLETE ===
