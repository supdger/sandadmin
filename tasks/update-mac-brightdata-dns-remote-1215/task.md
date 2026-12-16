# 给 Mac Clash Verge 的 Bright Data 加上 -dns-remote 实测 DNS 出口同国，若 Pixel 已授权同步更新手机 FlClash

## 铁律
1. 仅使用免费模型 `swe-2-1-high`；**严禁调用任何收费模型或收费子代理**。
2. **严禁在 `RESULT.md`、日志或任何提交中输出代理账号、密码或订阅 URL 明文**。
3. 严禁修改 `brain6`、`sh-demo`、`pet_retail`、进销存或 LuLu。

## 任务要求
1. 备份当前 `/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/profiles/Script.js` 为 `Script.js.bak-20261215-dnsremote`。
2. 在 `DECODO_1`（Bright Data）的 `username` 里追加 `-dns-remote`（与现有 `-route_err-block` 共存，若已存在则不重复加），用 `node --check` 校验后重载 Clash Verge / Mihomo，确认 HTTP 204 且零 error/fatal 日志。
3. **实测验证 Mac 侧 DNS 出口是否变为美国（同国）**：
   - 先测 `https://www.cloudflare.com/cdn-cgi/trace`、`https://ipinfo.io/json`（确认出口仍是美国 ISP `31.105.246.127`）。
   - 用真实走代理 `127.0.0.1:7897` 的 DNS 出口检测接口（例如 `https://edns.ip-api.com/json` 或在 `Script.js` 临时/只读核查 `ip.net.coffee` 对应 DNS 出口），实测记录 DNS 出口 IP 与归属国家（如果 Bright Data 对该 zone 不接受 `-dns-remote` 或 DNS 出口仍在新加坡，如实记录报错或实际返回，不要编造，并在报错时回滚到不带 `-dns-remote` 的可用状态）。
4. **顺手检查 Pixel 8 Pro 的 `adb devices`**：
   - 如果状态变为 `device`（已授权），立刻按 Mac 刚验证通过的同一套 Bright Data 配置（含相同参数、假节点过滤、原手机 Android 包名分流、STUN/WebRTC UDP 拦截、禁用 IPv6 与始终开启 VPN）生成手机版 FlClash YAML、备份旧配置并推送导入启用，记录结果。
   - 如果仍为 `unauthorized` 或未连接，如实记录一行跳过，不要反复重试。
5. `RESULT.md` 首段 5 行内写清：Mac `-dns-remote` 重载状态、实测出口 IP 与 DNS 出口 IP/国家、Pixel 同步状态；末行精确输出 `=== RUN COMPLETE ===`。
