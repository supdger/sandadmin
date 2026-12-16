# 将 Mac 上 Clash Verge 的 Script.js 切换为仅用 Bright Data（加 -route_err-block 禁止绕过机房）并重载实测

## 铁律
1. 仅使用免费模型 `swe-2-1-high`；**严禁调用任何收费模型或收费子代理**。
2. **严禁在 `RESULT.md`、日志或任何提交中输出代理账号或密码明文**。
3. 只修改 Mac 本机 Clash Verge 的 `Script.js` 并重载，不动手机、`brain6`、`sh-demo`、`pet_retail`、进销存或 LuLu。

## 任务要求
1. 备份当前 `/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/profiles/Script.js` 为 `Script.js.bak-20261215-brightdata`。
2. 从现有本机 `Script.js` 中读取已有的 Bright Data（`brd.superproxy.io:44445`）账号和密码（不要凭空写），按老板最新脚本结构更新 `Script.js`：
   - 仅保留一个 `DECODO_1`（`name: "Decodo-ISP-1"`，`type: "http"`，`server: "brd.superproxy.io"`，`port: 44445`，`udp: false`，`"dialer-proxy": "ISP前置"`）。
   - 在 `DECODO_1` 的 `username` 末尾追加 `-route_err-block`（若尚未带该后缀），彻底禁止 Bright Data 在纯 IP 目标时偷走新加坡/中转机房。
   - 注释掉 `DECODO_2`，`config.proxies = [DECODO_1].concat(config.proxies || [])`，`Claude专线` 分组 `proxies: ["Decodo-ISP-1"]`。
   - 保留已验证通过的假节点过滤、CF/检测域名 UDP REJECT、全部现有分流规则以及禁用 IPv6。
3. 用 `node --check` 校验语法，触发 Clash Verge / Mihomo 重载配置，确保内核零报错、`Claude专线` 指向 `Decodo-ISP-1`、`ISP前置` 保持香港专线可用节点。
4. 实测验证并写入 `RESULT.md`（严禁含账号密码）：
   - `https://www.cloudflare.com/cdn-cgi/trace`、`https://speed.cloudflare.com/meta`（带 Referer）、`https://ipinfo.io/json`、`https://claude.ai/`：确认域名请求全部正常通过 Bright Data ISP 出口（非新加坡机房，非狗狗节点）。
   - `https://1.1.1.1/cdn-cgi/trace`：确认被 `-route_err-block` 直接拦死报错（不再回落新加坡机房 IP）。
   - `RESULT.md` 首段 5 行内给出修改摘要、重载状态与上述实测结果，末行精确输出 `=== RUN COMPLETE ===`。
