# 通过 adb 将 Pixel 8 Pro 上的 FlClash 配置同步切换为 Mac 刚验证通过的 Bright Data ISP 配置

## 铁律
1. 仅使用免费模型 `swe-2-1-high`；**严禁调用任何收费模型或收费子代理**。
2. **严禁在 `RESULT.md`、日志或任何提交中输出代理账号、密码或订阅 URL 明文**。
3. 严禁修改 Mac 上的 Clash Verge、`brain6`、`sh-demo`、`pet_retail`、进销存或 LuLu，只读取 Mac 上 Clash Verge 的当前配置来生成并更新 Pixel 8 Pro 上的 FlClash 配置。

## 任务要求
1. 检查 `adb devices` 确认 Pixel 8 Pro 在线且已授权 USB 调试（如设备离线或未授权，在 `RESULT.md` 写明原因后立刻退出，不要反复重试）。
2. 从 Mac 本机 Clash Verge 目录（`/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/profiles/`）读取刚刚验证通过的 `Script.js` 与当前生效订阅，提取：
   - Bright Data `Decodo-ISP-1`（`brd.superproxy.io:44445`，`type: "http"`，`udp: false`，已带 `-route_err-block` 的账号和密码）。
   - 狗狗加速有效节点列表（过滤掉流量/套餐/到期类假节点，优先把香港专线放在 `ISP前置` 首位）。
3. 生成新版手机端 FlClash YAML 配置（保留之前已配好的全部 Android 防泄漏规则）：
   - `Claude专线` 仅含 `Decodo-ISP-1`（`"dialer-proxy": "ISP前置"`），无 `DIRECT` 回退。
   - 保留原有 Android 包名分流（ChatGPT、Claude、Gemini、相关客户端）、Claude/Gemini/CF/IP 检测域名分流、STUN WebRTC UDP 端口拦截（3478、5349、19302）、CF 与浏览器 UDP REJECT、关闭 `ipv6` 与 `dns.ipv6`。
4. 备份旧手机配置，将新版 YAML 推送到 Pixel 8 Pro 并直接导入 FlClash 设为当前启用配置（若手机锁屏或需点确认则在 `RESULT.md` 如实写明具体停在哪一步）；确保 Android 系统层对 FlClash 的「始终开启 VPN」和「阻止未使用 VPN 的连接」保持开启，且 FlClash VPN 处于运行状态。
5. 如可通过 adb 侧核实 FlClash 运行状态、活跃配置或手机侧出口检测（如 `www.cloudflare.com/cdn-cgi/trace` / `ipinfo.io`），一并记录脱敏结果到 `RESULT.md`。
6. `RESULT.md` 首段 5 行内写清：设备连接状态、配置导入与启用结果、防泄漏与始终开启 VPN 状态、实测出口结果（无账号密码）；末行精确输出 `=== RUN COMPLETE ===`。
