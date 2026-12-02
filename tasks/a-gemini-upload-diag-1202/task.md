只读诊断，不改任何配置，不重启任何程序，不派子代理，不再开会话，不用 Cursor。只读本任务点名的东西。

背景：老板 Mac 上 Gemini 桌面应用对话正常，传图失败（红色）。Clash Verge 脚本里已有 PROCESS-NAME,Gemini、PROCESS-NAME-REGEX,^Gemini.*、gemini.google.com、content-push.googleapis.com、push.clients6.google.com、usercontent.google.com、googleusercontent.com 等规则指向代理组“Claude专线”，加完仍失败。要查实传图时的连接到底走了哪条线。

步骤：
1. 找出 Gemini 应用的全部进程：`ps -axo pid,comm | grep -i gemini`，记下每个进程的可执行文件名（Clash 的 PROCESS-NAME 按这个名字匹配）和应用包路径。判断它是不是浏览器外壳（比如实际由 Chrome/Safari WebKit 的网络进程 com.apple.WebKit.Networking 发请求）。
2. 找到 Clash Verge（mihomo）的控制接口：在 `~/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/` 下的运行配置里读 external-controller 或 unix socket 和 secret（secret 不许写进任何输出）。
3. 用控制接口连续 20 分钟、每 2 秒抓一次 `/connections`，同时读同目录 logs/ 下最近 60 分钟的日志（日志里若记有连接，之前失败的几次传图也要找出来）。老板会在这期间每隔几分钟传一次图。筛出：进程名含 Gemini 或 WebKit 的连接，以及主机名含 google、gstatic、googleapis、googleusercontent、ggpht 的连接。
4. 对每个不同的（进程名，主机名）记：命中的规则、最终走的代理组链（chains）、网络类型（TCP/UDP）、有无 QUIC（UDP 443）。节点地址、账号、secret 一律不写。
5. 另查：这些主机里有没有走了“Claude专线”以外出口的；有没有 UDP 443 的连接；有没有连接是按 IP 没带主机名的（说明没嗅探到域名）。

写 RESULT.md：首段三四句大白话：传图的请求是哪个进程、发往哪个主机、有没有走专线、失败最可能卡在哪；哪些是查实的、哪些是推断。然后给一张表（进程名、主机、规则、出口组、TCP/UDP）。最后给“最小改动建议”：要加的规则原样可抄（每条一行，格式同 `"DOMAIN,xxx,Claude专线",`），没查实原因就写没查实，不硬给。若 20 分钟内没抓到任何 Gemini 传图相关连接，照实写。最后一行输出 === RUN COMPLETE ===
