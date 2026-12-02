# 技术总监 18:23 调通 Antigravity CLI 的只读核查

大白话结论：总监 18:23 是用一个手写 bash 脚本 `run.sh` 在这台 Mac 上直接跑 `agy` 的 print（无人值守）模式，和上午助理那次用的是同一个二进制、同一份登录凭据、请求同一个谷歌接口域名，代理规则对两次流量的处理也完全一样。真正不同的是：谷歌服务器上午那次识别到出口位置是 CN（中国大陆）直接拒绝，傍晚那次出口位置不是 CN 就放行了——也就是说差别在网络出口 IP，不在调用方式。至于上午为什么会走 CN 出口（是没进代理、还是代理当时选的节点问题），本机可读文件里没有留下证据，代理软件没有连接级日志可查，环境变量部分是另一项诊断任务（agy-proxy-diag-1201）的范围，本任务未重复。

## 1. goal-pilot-neon-audit-1201 目录与调用方式

文件清单（`~/agent-work/grokbot/goal-pilot-neon-audit-1201/`）：

| 文件 | 大小 | 修改时间 |
| --- | --- | --- |
| `run.sh` | 237 B | 12-01 18:23 |
| `run.pid` | 6 B（内容 45798） | 12-01 18:23 |
| `run.log` | 1781 B | 12-01 18:35 |
| `PROMPT.md` | 3940 B | 12-01 18:23 |
| `03_audit_report.md` | 8363 B | 12-01 21:06 |
| `03_audit_report.neon-raw.md` | 8363 B | 12-01 21:06 |
| `input/`（01_spec.md 18557B、02_acceptance.yaml 6793B、03_audit_report.md 模板 900B、commits.json 10472B、commits.txt 269B、files.txt 501B、head.txt 423B、pr-147.diff 38775B） | — | 12-01 18:22–18:23 |

`run.sh` 原文（无任何密钥）：

```bash
#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")"
echo $$ > run.pid
exec /Users/supdger/.local/bin/agy \
  --sandbox \
  --model gemini-4-neon-medium \
  --dangerously-skip-permissions \
  --print="$(cat PROMPT.md)" \
  >> run.log 2>&1
```

要点：

- 完整命令行就是上面这些参数，提示词 3939 字符全部来自本目录 `PROMPT.md`（TASK-20261201-01 / PR #147 独立审校指令）；没有 `--output-format`、没有 `--add-dir`，工作区就是脚本所在目录本身（日志证实 `workspaceDirs=[.../goal-pilot-neon-audit-1201]`）。
- 脚本本身不设任何环境变量，也没有 source 别的文件；命令行里没有 API 密钥。
- 发起程序：run.log 前两行是 `Tue Dec  1 18:23:30 PST 2026` 和 `starting gemini-4-neon-medium audit for PR 147 @ 399c1164`，这两行**不是 run.sh 自己写的**（run.sh 里没有相应 echo），说明外层还有个包装动作先写横幅再执行 run.sh。但 grokbot 的 `queue_runner.log` 停在 11-06、`devin-queue/` 各脚本和 `job_runner.sh`/`queue_runner.sh` 都没有这种横幅格式，全仓检索也没有任何脚本引用 `goal-pilot-neon-audit`；`~/.zsh_history` 最后修改停在 11-27。**所以从哪个程序/会话发起（终端还是 Grok 的本地执行器）查不到**，只能确认是一次 ad-hoc 的 shell 调用，不是走 grokbot 已有队列机制。input/ 下的 PR 材料（diff、commits 等，18:22–18:23 生成）也无脚本出处，像是发起前手工/临时命令准备的。
- 登录方式：用的是**缓存的谷歌账号登录态（OAuth），不是接口密钥**。agy 日志明确：`Print mode: not authenticated, trying silent auth` → `silent auth succeeded`；`~/.gemini/oauth_creds.json`（11-04 起）存在。上午那次日志同样是这两行，方式相同。
- 18:21:32（run.sh 前约两分钟）还有一次 agy 交互式启动（pid 45292，工作目录 `/Users/supdger`，非 print 模式，日志只有 93 行、4 秒即止，没有任何生成请求），目的查不到，时间上像是正式跑之前的试探性打开。

## 2. grokbot 今天修改的 .md/日志里关于这次 Neon 调用的记载（原样摘录）

`~/agent-work/grokbot/交接-实时进度.md`（21:39 修改）：

> 不能：Devin 子进程能调起 Antigravity 的 `agy` CLI，但不能完成 Neon 检查；API 返回 `FAILED_PRECONDITION (code 400): User location is not supported for the API use.`，未发生可验证的 Neon 生成。

> 2026-12-01 助理：总监 18:20 回复已接手，将先独立核 #147，再用 Neon 另开新会话审校并填 03。这不是已经审完。仍不合、不发布。

`~/agent-work/grokbot/account-handoff/account-handoff/进度.md`（gmail-import-1128/进度.md 同步一致）：

> 关于 #147 的总监核验，提醒一处已实测的事实，免得白等：助理 2026-12-01 上午在这台 Mac 上用 agy 调 Neon 做检查，接口返回 FAILED_PRECONDITION (code 400): User location is not supported for the API use，token 为 0，没有生成任何内容。助理没有绕过限制，也没有改配置。

> Neon 如果实际跑通了，请在进度文件里写明调用时间和返回情况。老板 20:53 在问这两关的进展。

> 更正助理 21:10 的留言：03 审校报告写明 Neon 已于 18:23–18:35 跑通出初稿，总监 21:02 复核定稿。助理说“Neon 可能跑不通”是错的，作废。助理上午那次被地区限制拒绝是事实，但不代表现在不通。

`goal-pilot-neon-audit-1201/03_audit_report.md`（审校报告自述过程）：

> 审校过程：2026-12-01 18:23–18:35 PT，Antigravity 新会话 `gemini-4-neon-medium`（工作目录 `/Users/supdger/agent-work/grokbot/goal-pilot-neon-audit-1201/`，不续写稿会话）出初稿；2026-12-01 21:02 PT 起由技术总监对照完整文件独立核证并纠正一处误判后再定稿。

记载里没有先失败再成功的记录：18:23 这次是首次正式跑就成功；18:21 那次交互式启动没有发起过生成。也没有任何文字解释总监对网络做过什么。

## 3. `~/.local/bin/agy` 是什么、进程名是什么

- `file` 结果：`Mach-O 64-bit executable arm64`，231602128 字节（约 221 MB），不是符号链接（`ls` 显示 `-rwxr-xr-x` 普通文件、`readlink` 无输出），没有 shebang——开头是 Mach-O 二进制头，不是脚本。
- 二进制内嵌的是 Go 语言运行时形态：日志全部是 glog 格式（`I1201 18:23:30 ... server.go:2854]`、`resolver.go`、`printmode.go` 等 Go 源文件名），版本 1.5.20/语言服务器 1.5.21。
- 运行时进程名判断为 **`agy`**，依据：(1) 它是直接执行的 Mach-O 二进制，不经过 node/python 等解释器，macOS 内核进程名（comm）取可执行文件名即 `agy`；(2) run.pid=45798 与 18:23 日志 `Starting language server process with pid 45798` 相同，说明实际发 HTTP 请求的语言服务器就是这个 agy 进程本身，不是另外命名的子程序；CLI 安装目录 `~/.gemini/antigravity-cli/bin/` 里只有 `webm_encoder` 和 61 字节的 `agentapi`，没有第二个可执行体。
- 因此对代理软件的按进程名匹配来说，两次调用看到的进程名都是 `agy`，不会命中 `PROCESS-NAME,Gemini/ChatGPT/Claude` 那三条规则（那三条匹配的是桌面 App，不是这个 CLI）。

## 4. agy 的配置/日志目录与两次请求的接口域名、返回码

存在的目录：`~/.gemini/`（其中 **`~/.gemini/antigravity-cli/`** 是这个 CLI 的数据目录，agy 日志原话 `CLI app data directory: /Users/supdger/.gemini/antigravity-cli`）、`~/.gemini/antigravity/`（IDE 侧）、`~/.antigravity-ide/`、`~/Library/Application Support/Antigravity` 与 `Antigravity IDE`。`~/.config/antigravity*` 不存在。`~/.gemini/antigravity-cli/settings.json` 只有 trustedWorkspaces 一项，与请求地址无关。

与请求地址有关的事实（均出自 `~/.gemini/antigravity-cli/log/cli-*.log`）：

- 请求的主接口域名是 **`daily-cloudcode-pa.googleapis.com`**（`/v1internal:loadCodeAssist`、`fetchAvailableModels`、`streamGenerateContent?alt=sse`）；辅助域名 `aicode.googleapis.com`（`fetchConfig`、`fetchLicenses`，失败时可降级到主链路，日志称 fallback to CCPA）。**两次调的是同一套域名。**
- 上午失败那次（`cli-20261201_090158.log`，print 模式，`gemini-4-neon-low`，工作区 `model-routing-test-1201/proj`）：
  - 09:02:00 `silent auth succeeded`（登录本身成功）；
  - 09:02:01 `aicode.googleapis.com` fetchConfig 返回 **403 PERMISSION_DENIED：`Your location is not eligible for this service at this time. Detected location: CN.`**（原文另有 `AICode rejected request with LOCATION_NOT_ELIGIBLE`）；
  - 09:02:05 生成请求失败 **`FAILED_PRECONDITION (code 400): User location is not supported for the API use.`**，token 全 0，未发生生成（`NEON_RAW.json` 同文）。这是谷歌服务器按出口 IP 判地区的标准拒绝。
- 傍晚成功那次（`cli-20261201_182330.log`，print 模式，`gemini-4-neon-medium`，pid 45798 与 run.pid 一致）：
  - 18:23:32 `silent auth succeeded`；
  - 18:23:34 `aicode.googleapis.com` fetchConfig **不是 403，而是超时**（`context deadline exceeded`），降级到主链路；
  - 18:33:45–18:35:34 在 `daily-cloudcode-pa.googleapis.com/v1internal:streamGenerateContent` 连续成功（多条带 ResponseID 的记录），全程没有再出现 CN/location 字样；18:35 收尾，与 run.log、审校报告的 18:23–18:35 吻合。

## 5. 代理软件连接日志（18:20–18:40 与上午失败时段）

代理软件是 Clash Verge（verge-mihomo 内核），TUN 模式 + rule 模式（`enable_tun_mode: true`、`mode: rule`）。

**逐连接日志读不到**：`logs/` 下只有应用层日志（latest.log 等，只记订阅更新、窗口事件，不含连接）；`service-logs/service/` 是空的；mihomo 内核没有落盘的连接级日志文件。所以「18:20–18:40 和上午时段 agy 连接各命中什么规则、走了哪个组」**没有直接记录，读不到**。

能从静态运行配置（`clash-verge.yaml`，12-01 05:16 起全天未变，早于两次调用）确定推演的规则命中（这是事实，不是连接记录）：

- 三条进程名规则 `PROCESS-NAME,Gemini/ChatGPT/Claude → Claude专线` 对 `agy` **不生效**（见第 3 节）；
- 域名精确规则里只有 `generativelanguage.googleapis.com` 等少数域名走 `Claude专线`；agy 实际请求的 `daily-cloudcode-pa.googleapis.com` 和 `aicode.googleapis.com` **不在其中**；
- 这两个域名按顺序只会命中 `DOMAIN-KEYWORD,google → 狗狗加速.com`（select 型策略组），兜底 `MATCH → 狗狗加速.com` 也是同一目标。上午和傍晚命中的是**同一条规则、同一个组**，规则层面两次无差别；
- 该组为 select 型，选项里不含 DIRECT，但嵌套引用了 `♻️自动选择`（url-test 自动测速切换）等子组，实际出口节点随选择/测速结果变化，历史选择状态无文件可查。

## 6. 结论：上午失败 vs 18:23 成功

查到的事实：

- **发起方式：不同。** 上午是助理的 Devin 子进程里调起，参数为 `--add-dir <proj> --model gemini-4-neon-low --output-format json --print-timeout 90s --disable-slash-commands -p '<提示词>'`（退出码 3）；傍晚是 bash 脚本 `run.sh` 调起，参数为 `--sandbox --model gemini-4-neon-medium --dangerously-skip-permissions --print="$(cat PROMPT.md)"`，工作目录即任务目录。模型 ID 也不同（neon-low vs neon-medium），但两者走同一接口域名。
- **进程名：相同。** 两次都是同一个 Mach-O 二进制直接执行，进程名都是 `agy`，都不命中任何进程名专线规则。
- **请求域名：相同。** 都是 `daily-cloudcode-pa.googleapis.com` 为主、`aicode.googleapis.com` 为辅；都用缓存 OAuth 登录态静默认证（不是接口密钥），且两次 silent auth 都成功。
- **线路结果：不同。** 规则命中层面两次完全相同（`DOMAIN-KEYWORD,google → 狗狗加速.com` 组）；但谷歌服务器上午检测到出口位置是 CN 并拒绝（403 `Detected location: CN` + 400 `User location is not supported`），傍晚没有 CN 拒绝且生成成功——即傍晚的实际出口 IP 在支持地区，上午的在 CN。

查不到的部分：

- 上午那次流量为什么以 CN 位置出口（是没进代理核心直连出去、组内当时所选节点/嵌套 url-test 组的状态、还是 IPv6/DNS 路径差异）：代理无连接级日志，无文件证据。调用环境变量（代理变量等）属 agy-proxy-diag-1201 范围，本任务未查。
- 总监 18:23 那次具体从哪个程序/会话发起（终端还是 Grok 本地执行器）：无记录；只能确认不是 grokbot 现有队列脚本。
- 总监在 18:20–18:23 之间是否对代理做过手动切换：应用层日志该时段无任何条目，查不到（19:51 有一次订阅自动更新，已在成功之后，与本次无关）。

需要人工点击、密码、sudo 的步骤：本次核查未遇到（Clash Verge 控制接口按任务要求未调用）。
