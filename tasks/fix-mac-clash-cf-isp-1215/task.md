# 诊断并修复 Mac 上 Clash Verge 新版 Script.js 导致 Cloudflare (CF) 出口走狗狗加速而非 ISP IP 的问题

## 铁律
1. 仅使用免费模型 `swe-2-1-high`；**严禁调用任何收费模型或收费子代理**。
2. **严禁在 `RESULT.md`、日志或任何提交中泄露代理账号、密码或订阅 URL**（只写脱敏后的结构、IP 段或节点名）。
3. 严禁触碰 `brain6`、`sh-demo`、`pet_retail`、进销存或 LuLu 规则。只处理本机 Clash Verge 的 `Script.js` 与分组配置。
4. 改任何文件前必须先做时间戳备份（如 `Script.js.bak-20261215`）。

## 问题背景（老板原话）
- 老板对比了 Clash Verge 全局扩展脚本里的「新版（未注释部分）」和「旧版（被注释部分）」：
  - 旧版（`IPRoyal-ISP`，`type: "http"`，`dialer-proxy: "狗狗加速.com"`）：CF 出口和 IP 检测统一都是 ISP 的 IP。
  - 新版（`DECODO_1` `type: "socks5"` + `DECODO_2` `type: "http"` `brd.superproxy.io:44445` + `ISP前置` 分组）：会导致 CF 出口用的是狗狗加速节点 IP，而不是 ISP IP。
- 老板明确要求：**先只改 Mac（不动手机）**；老板后面要用 `DECODO_2`；改完必须零报错、实测确认 CF 出口统一为 ISP IP。

## 执行步骤
1. **定位并读取当前 Clash Verge 配置与运行状态**：
   - 找到 Clash Verge 的配置目录（通常在 `~/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/`），读取当前生效的 `Script.js`、`clash-verge.yaml`（确认 mixed-port 与 external-controller 地址/secret）。
   - 调用 Mihomo Controller API 查看当前 `Claude专线`、`ISP前置`、`狗狗加速.com` 各分组实际选中的节点、延迟与加载状态，以及 `/logs` 中是否有脚本或节点报错。
2. **用真实 `curl` 复现并抓准根因**：
   - 通过 Clash Verge 代理端口实测：
     - `https://www.cloudflare.com/cdn-cgi/trace`
     - `https://1.1.1.1/cdn-cgi/trace`
     - `https://speed.cloudflare.com/meta`
     - `https://ipinfo.io/json`
     - 以及查看 Mihomo `/connections` 中这些连接实际命中的规则与节点链，找出新版为什么导致 CF 走了狗狗加速节点的**确切根因**（不靠猜）。
3. **备份并修复 `Script.js`（确保 `DECODO_2` 可用且零报错）**：
   - 备份原 `Script.js` 为 `Script.js.bak-20261215`。
   - 按实测根因精准修复 `Script.js`（保持老板原账号密码不变、确保 `DECODO_2` 为主用/可选且正常、确保 `ISP前置` 不会选到流量提示假节点、确保 CF 相关域名与 UDP/QUIC 规则语法 100% 被当前 Mihomo 内核零报错接受）。
   - 触发 Clash Verge / Mihomo 重载配置（若需重启内核或重载配置确保生效，且不破坏当前其他正常代理连接）。
4. **修复后实测验证**：
   - 重新 `curl` 实测 `www.cloudflare.com/cdn-cgi/trace`、`1.1.1.1/cdn-cgi/trace`、`speed.cloudflare.com/meta`、`ipinfo.io/json`、`claude.ai`（仅测连通性/状态码），确认 CF 出口与 IP 检测全部统一走 ISP IP（绝非狗狗加速节点 IP），且 Clash Verge / Mihomo 零报错。
5. **输出 `RESULT.md`**：
   - 首段 5 行内写清：1）实测定位到的确切根因；2）修改了 `Script.js` 哪几处及备份路径；3）修复前后 CF 与 ipinfo 的实测出口对比（脱敏，绝不输出任何账号密码）；4）`DECODO_2` 当前状态；5）是否零报错生效。
   - 末行精确输出 `=== RUN COMPLETE ===`。

## 补充硬约束
- **不要盲目添加会导致 Clash Verge / Mihomo 报错的 UDP REJECT 规则行**；所有修改必须以本机实际重载零报错、并通过真实 `curl` 验证 CF 出口为 ISP IP 为准。
- 只改 Mac，不动手机。
