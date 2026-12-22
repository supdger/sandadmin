# 检查并放开本机 LuLu（及代理规则）对百度搜索与宝塔地址的误拦截

老板反馈：本机 LuLu 把百度搜索（`baidu.com` 等）以及部分宝塔相关地址（`bt.cn`、宝塔面板等）过滤导致无法访问。

## 执行要求（本机免费 SWE，严禁调用任何收费模型）
1. 只检查与网络过滤相关的配置，**严禁使用需要交互密码的 `sudo`（避免卡住）**，严禁改动任何项目代码仓库或发版文件。
2. 全面排查以下位置：
   - LuLu 偏好设置与拦截列表：`~/Library/Preferences/com.objective-see.lulu*.plist`、`/Library/Objective-See/LuLu/`（只读查看 `rules.plist`、`preferences.plist` 或 `defaults read com.objective-see.lulu.app`）
   - 若本机同时启用了 Clash / Mihomo / FlClash / Surge 等代理或分流规则（如 `~/.config/clash*`、`~/Library/Application Support/*clash*`、`~/.config/mihomo*`），顺带排查是否把 `baidu`、`bt.cn` 或宝塔 IP 误写进了 REJECT/BLOCK 规则（尤其核对之前 `update-mac-clash-brightdata-block-1215` 改动过的规则有没有误伤）。
3. **能直接无交互修复的（用户可写配置文件）直接修复并生效**：
   - 先备份原文件（到 `/tmp/lulu-backup-1221/`，但不要留在仓库里）
   - 放开对 `baidu.com`、`*.baidu.com`、`bt.cn`、`*.bt.cn` 及误拦的宝塔地址的拦截，保留其余安全/广告/BrightData 拦截规则不变
   - 用 `curl -I --max-time 8 https://www.baidu.com` 和 `curl -I --max-time 8 https://www.bt.cn` 实测验证是否恢复可访问
4. **若确认是 `/Library/Objective-See/LuLu/rules.plist`（root 权限保护，无 sudo 无法直接改）**：
   - 精确列出拦住百度和宝塔的具体规则名称/Endpoint/黑名单 URL，给出最短 1 步精准定位供老板处理，绝不猜、绝不卡死等待密码。
5. 输出简明结论（根因、已做的修复、实测 curl 结果、以及若需 root 权限时剩下的唯一动作），且末行必须精确输出：
=== RUN COMPLETE ===
