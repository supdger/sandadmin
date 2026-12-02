# agy-neon-timeout-diag-1201 只读：查 Neon 加规则后超时卡在哪一段

你本身就是执行这项任务的会话，不许再开下级会话，不派子代理。不使用 Cursor。只用默认免费模型。全程只读，只允许在本任务工作目录写 RESULT.md。不改任何配置、规则、脚本、仓库；不重启或重载代理软件；不调代理软件控制接口；不停止或启动任何 MCP 服务。不输出节点、订阅、账号、token、Key。

背景：老板 22:52 把 `PROCESS-NAME,agy`、`DOMAIN,daily-cloudcode-pa.googleapis.com`、`DOMAIN,aicode.googleapis.com` 三条规则指向 `Claude专线` 后，22:56 和 22:58 两次 `agy --model gemini-4-neon-low --print-timeout 45s` 都 45 秒超时，日志里没有 `streamGenerateContent`，也没有地区拒绝；同时出现 `MCP: 1 server(s) still connecting after 30s: codegraph`。21:49（加规则前）同样的命令成功。要分清是专线到这两个域名不通或很慢，还是本地 codegraph MCP 拖住。

## 要做的事

1. 用 curl 各测 3 次，记录每次的 http 状态码、`time_connect`、`time_appconnect`、`time_total`、退出码（`-m 20`，`-o /dev/null -s -w`）：
   - `https://daily-cloudcode-pa.googleapis.com/`
   - `https://aicode.googleapis.com/`
   - 对照：`https://generativelanguage.googleapis.com/`（老规则里本来就走专线）
   - 对照：`https://www.google.com/generate_204`（走默认线路）
   只看通不通和耗时，不带任何登录凭据。
2. 查 codegraph MCP：agy 的 MCP 配置文件在哪（只列路径和 codegraph 这一项的启动命令，隐去密钥）；该命令对应的程序是否存在；21:49 那次日志（`~/.gemini/antigravity-cli/log/cli-20261201_214927.log`）里 codegraph 是怎么连上的、用了几秒；22:56 那次为什么 30 秒还没连上（日志原文）。
3. 调一次 agy，给足时间，只此一次：
   ```bash
   ~/.local/bin/agy --print="只回答 ok" --model gemini-4-neon-low --print-timeout 150s
   ```
   记录退出码、stdout、stderr、总耗时。读对应的最新 `cli-*.log`：`fetchConfig` 结果、有没有 `streamGenerateContent`（带时间）、有没有 `Detected location`、codegraph 连接情况、用户消息发出到首个生成请求之间隔了多久。不许调第二次。
4. 结论：超时卡在哪一段，哪些是查实的、哪些只是推断。分三种情况明确写：专线到这两个域名不通或很慢；专线通但 agy 被 codegraph 拖住；两者都有或都不是。
5. 如果查实是规则导致，写明最小的调整建议是什么（比如只去掉哪一条），但不要替老板改。

RESULT.md 第一段两三句大白话写结论。

最后一行输出：
=== RUN COMPLETE ===
