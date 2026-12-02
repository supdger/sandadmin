# agy-neon-timeout-diag-1201 只读诊断结果

结论：没有查实“专线到这两个域名不通”；22:56 和 22:58 最直接的卡点是 agy 在本地等 codegraph MCP，生成请求没有走到能看见 `streamGenerateContent` 的阶段。23:27 按授权只调了一次 150 秒，结果 14.7 秒就成功返回 `ok`，说明这三条规则至少不是必然把 Neon 卡死。codegraph 本身确实有问题：命令文件存在，但它依赖的内置 `node` 缺失，所以不可能正常完成 MCP 连接；只是它为什么有时拖住、有时不拖住，只能根据日志推断，不能百分百钉死。

## 1. curl 连通性测量

测量命令使用 `-m 20 -o /dev/null -s -w`，不带任何登录凭据。`404` 对这些裸域名根路径是正常可达表现，说明 TLS 和 HTTP 已经打到 Google 前端；它不是业务接口鉴权结果。

| URL | 次数 | 退出码 | HTTP | time_connect | time_appconnect | time_total |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `https://daily-cloudcode-pa.googleapis.com/` | 1 | 0 | 404 | 0.004755 | 0.827946 | 1.100026 |
| 同上 | 2 | 0 | 404 | 0.003516 | 1.518921 | 2.162802 |
| 同上 | 3 | 0 | 404 | 0.003907 | 0.837266 | 1.112506 |
| `https://aicode.googleapis.com/` | 1 | 0 | 404 | 0.004619 | 0.852069 | 1.138502 |
| 同上 | 2 | 0 | 404 | 0.003528 | 0.842556 | 1.131473 |
| 同上 | 3 | 0 | 404 | 0.001991 | 0.835155 | 1.124302 |
| `https://generativelanguage.googleapis.com/` | 1 | 0 | 404 | 0.004165 | 0.831120 | 1.106540 |
| 同上 | 2 | 0 | 404 | 0.004181 | 0.866307 | 1.140510 |
| 同上 | 3 | 0 | 404 | 0.003683 | 0.833606 | 1.447972 |
| `https://www.google.com/generate_204` | 1 | 0 | 204 | 0.005131 | 0.244742 | 0.459237 |
| 同上 | 2 | 0 | 204 | 0.004104 | 0.385890 | 0.849273 |
| 同上 | 3 | 0 | 204 | 0.009425 | 0.260656 | 0.473099 |

解读边界：本机有 TUN/fake-ip 类接管时，`time_connect` 更像连到本地/虚拟入口，不代表真实远端 TCP 耗时；更有参考价值的是 `time_appconnect` 和 `time_total`。三个 `*.googleapis.com` 裸域名的 TLS/总耗时基本同一量级，`www.google.com/generate_204` 更快；这说明两个新域名现在不是“不通”，也没有慢到能解释 45 秒无响应。

## 2. 规则状态

当前生成的运行配置文件仍是 22:52:07 那版；三条规则仍在原位置：

- 第 1383 行：`PROCESS-NAME,agy`
- 第 1384 行：`DOMAIN,daily-cloudcode-pa.googleapis.com`
- 第 1385 行：`DOMAIN,aicode.googleapis.com`

我只确认了规则存在和文件修改时间，没有调用代理软件控制接口，也没有改配置。

## 3. codegraph MCP 配置与程序状态

agy 的用户级 MCP 配置文件：

`/Users/supdger/.gemini/config/mcp_config.json`

其中 codegraph 这一项是：

```json
{
  "command": "/Users/supdger/Documents/Codex/tools/codegraph/node_modules/.bin/codegraph",
  "args": ["serve", "--mcp"],
  "env": {
    "CODEGRAPH_NO_UPDATE_CHECK": "1",
    "CODEGRAPH_TELEMETRY": "0"
  }
}
```

文件层面检查：

- 上面的 `command` 存在，并且是可执行文件。
- 它是软链接，真实指向：`/Users/supdger/Documents/Codex/tools/codegraph/node_modules/@colbymchenry/codegraph/npm-shim.js`。
- shim 会进一步转到平台包：`/Users/supdger/Documents/Codex/tools/codegraph/node_modules/@colbymchenry/codegraph-darwin-arm64/bin/codegraph`。
- 但平台包根目录里缺少它要执行的内置运行时：`.../codegraph-darwin-arm64/node`。

用 `--version` 做不启动 MCP 的只读验证，退出码是 `126`，错误为：

```text
.../bin/codegraph: line 21: .../codegraph-darwin-arm64/node: No such file or directory
.../bin/codegraph: line 21: exec: .../codegraph-darwin-arm64/node: cannot execute: No such file or directory
```

所以结论不是“codegraph 配置文件路径写错”：入口命令确实存在；真正坏的是平台包缺了内置 `node`，程序实际跑不起来。agy 日志却只说 `still connecting`，没有把这个问题直接报出来；这像是 agy 的 MCP 连接层没有正确把子进程快速失败转化成“连接失败”，仍在等握手。后半句是推断，日志本身没有写原因。

## 4. 21:49 成功日志

文件：`~/.gemini/antigravity-cli/log/cli-20261201_214927.log`

关键事实：

```text
W1201 21:49:34.408635 ... AICode request for fetch_config failed (... https://aicode.googleapis.com/v1alpha:fetchConfig ... context deadline exceeded); falling back to CCPA
I1201 21:49:34.590440 ... Sending user message to conversation ...
I1201 21:49:36.267143 ... externalMonitorConfigManager: initialized with embedded config (3 monitors)
I1201 21:49:39.671916 ... URL: https://daily-cloudcode-pa.googleapis.com/v1internal:streamGenerateContent?alt=sse ... ResponseID: ...
```

- `fetchConfig` 在成功这次也超时并 fallback 到 CCPA，所以这个超时本身不是失败充分条件。
- 用户消息发出到日志里首个 `streamGenerateContent` 记录相隔约 `5.081` 秒。日志没有单独的“请求刚发出”行，因此这只能算首个生成请求证据出现的时间，不能证明真实网络请求的确切发起时刻。
- 整份日志没有 `Detected location` / `detected_location`。
- 整份日志没有任何 `codegraph` 字样，也没有“连接成功”记录。因为整个命令约十几秒内结束，没活到“30 秒仍未连接”的告警点，所以“21:49 codegraph 是怎么连上的、用了几秒”查不到；更严格地说，没有证据证明它当时连上过。

## 5. 22:56 / 22:58 两次失败日志

### 22:56

文件：`~/.gemini/antigravity-cli/log/cli-20261201_225646.log`

关键原文：

```text
W1201 22:56:52.999377 ... AICode request for fetch_config failed (... https://aicode.googleapis.com/v1alpha:fetchConfig ... context deadline exceeded); falling back to CCPA
I1201 22:56:53.054426 ... Sending user message to conversation ...
I1201 22:57:16.535077 ... MCP: 1 server(s) still connecting after 30s: codegraph
W1201 22:57:38.084755 ... Print mode: print timeout after 45s with turn in progress after 1732 polls (printed=0)
E1201 22:57:38.086752 ... turn.go:108] Failed to append MCP servers from specs: context canceled
```

事实：

- 用户消息 22:56:53 已转发进会话。
- 到 45 秒超时为止，整份日志没有 `streamGenerateContent`。
- 没有 `Detected location` / `detected_location`。
- 超时取消时，`turn.go` 报的是 `Failed to append MCP servers from specs: context canceled`；这表示 turn 初始化里追加 MCP server 的步骤直到取消都没完成。
- `still connecting after 30s` 的计时起点大约是进程启动 22:56:46 附近，不是从用户消息 22:56:53 才开始算。

### 22:58

文件：`~/.gemini/antigravity-cli/log/cli-20261201_225800.log`

关键原文：

```text
I1201 22:58:05.640646 ... Sending user message to conversation ...
I1201 22:58:30.582274 ... MCP: 1 server(s) still connecting after 30s: codegraph
W1201 22:58:50.657793 ... Print mode: print timeout after 45s with turn in progress after 1732 polls (printed=0)
E1201 22:58:50.659213 ... turn.go:108] Failed to append MCP servers from specs: context canceled
```

同样没有 `streamGenerateContent`，也没有地区检测记录。

## 6. 23:27 授权的一次 150 秒调用

只调用了这一次：

```bash
~/.local/bin/agy --print="只回答 ok" --model gemini-4-neon-low --print-timeout 150s
```

结果：

- 退出码：`0`
- stdout：`ok\n`
- stderr：空
- Python 计时总耗时：`14.706` 秒

对应日志：`~/.gemini/antigravity-cli/log/cli-20261201_232726.log`

关键原文：

```text
I1201 23:27:31.146617 ... Print mode: silent auth succeeded
W1201 23:27:32.642858 ... AICode request for fetch_config failed (... https://aicode.googleapis.com/v1alpha:fetchConfig ... context deadline exceeded); falling back to CCPA
I1201 23:27:32.720042 ... Sending user message to conversation ...
I1201 23:27:34.885355 ... externalMonitorConfigManager: initialized with embedded config (3 monitors)
I1201 23:27:39.858902 ... URL: https://daily-cloudcode-pa.googleapis.com/v1internal:streamGenerateContent?alt=sse ... ResponseID: ...
```

复核结果：

- `fetchConfig`：仍是 `context deadline exceeded`，随后 fallback 到 CCPA；成功和失败日志里它表现一样，所以它不是本次成败分界。
- `streamGenerateContent`：有，时间是 23:27:39.858902，并带 `ResponseID`。
- 用户消息发出到首个 `streamGenerateContent` 日志记录：约 `7.139` 秒。日志仍没有独立请求发起行，所以这只是首个生成请求证据出现的时间。
- `Detected location` / `detected_location`：没有。
- `codegraph`：整份日志 0 次出现；没有 `still connecting`，但也没有连接成功记录。由于进程 14.7 秒就结束，没到 30 秒告警点，不能据此证明 codegraph 连上了。
- `Failed to append MCP servers from specs`：没有。

## 7. 三种情况判定

### 情况一：专线到这两个域名不通或很慢

**未查实，且不像稳定成立。**

支持这个判断的证据：

- curl 对 `daily-cloudcode-pa.googleapis.com` 和 `aicode.googleapis.com` 都能在约 1.1～2.2 秒拿到 HTTP 响应；与原本就走专线的 `generativelanguage.googleapis.com` 处于同一量级。
- 22:56 失败当时，`daily-cloudcode-pa.googleapis.com` 的 `loadCodeAssist`、`fetchAvailableModels` 都在几秒内返回过，说明当时这个域名不是整体不通。
- 23:27 在规则配置仍是 22:52 那版的情况下，`streamGenerateContent` 7 秒左右出现成功响应，整个命令 14.7 秒完成。

保留的不确定性：curl 裸路径不能模拟带鉴权的大请求/流式 POST；22:56 当时是否存在短暂的流式接口或出口波动，现有日志无法完全排除。

### 情况二：专线通但 agy 被 codegraph 拖住

**这是三次证据里最接近的答案；对 22:56/22:58 两次失败，直接可见卡点确实是本地 MCP 初始化。**

已查实部分：

- 两次失败都没有 `streamGenerateContent` 成功证据。
- 两次失败都出现 `MCP: 1 server(s) still connecting after 30s: codegraph`。
- 两次失败在 45 秒取消时都报 `Failed to append MCP servers from specs: context canceled`。
- codegraph 入口存在，但实际平台包缺内置 `node`，`--version` 直接以 126 失败；所以它不是一个健康可连的 MCP server。

推断部分：

- agy 很可能在 turn 初始化时等待 MCP server 规格/连接，codegraph 失败没有被及时识别，导致 turn 卡在 `append MCP servers from specs`，于是 45 秒内走不到生成阶段。
- 但这不是百分之百钉死：21:49 和 23:27 成功时日志没有任何 codegraph 连接成功记录；18:23 的长任务日志里也反复出现 codegraph `still connecting`，最后却又完成了多次 `streamGenerateContent`。所以 codegraph 的拖累像是取决于 agy 内部初始化顺序/等待时机的竞态，不是每次必现。

### 情况三：两者都有或都不是

**不能完全排除，但没有必要先这么认定。**

“专线瞬时有问题”无法被现有证据彻底排除；不过失败日志里已经有明确的本地 MCP 卡点，而成功复测又证明规则不是必然失败，所以当前最合理的排序是：先处理 codegraph，再看是否还有网络问题。

## 8. 最小调整建议

因为没有查实是规则导致，**不建议据此删除任何一条域名规则**；我也没有替老板改。

如果老板只是想做一个最小风险的对照实验，最宽的一条是 `PROCESS-NAME,agy`，最小实验是只去掉这一条、保留两个 `DOMAIN` 规则；但这只是对照实验，不是本次查实后的修复结论。

更像真正修复方向的是处理 codegraph MCP：要么修复它缺失的平台运行时，要么在不需要它时先移除/禁用这项 MCP 配置。此操作涉及配置变更，本次未执行。
