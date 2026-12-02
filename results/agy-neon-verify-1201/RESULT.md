# agy-neon-verify-1201 只读验证结果

三条规则已经在当前生成的运行配置里，也都指向 `Claude专线`，并排在泛 `google` 规则前面；按运行配置修改时间看，新规则已经重载生效。两次 Neon 最小调用都没通，都是 45 秒超时、stdout 为空。日志没有写谷歌这次识别的地区；`aicode.googleapis.com` 不是 403，而是超时，且这两次都没有出现 `streamGenerateContent` 成功记录。

## 1. Clash Verge/mihomo 运行配置

检查的当前运行配置文件：

`/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge.yaml`

文件修改时间：

```text
2026-12-01 22:52:07
```

该时间晚于 22:40，按本次任务给定的判断标准，新规则已经重载生效。Clash Verge 日志还显示 22:52:04 和 22:52:07 各有一次配置验证成功；我没有调用代理软件控制接口。

运行配置 `rules` 里的三条原文和位置：

```text
1383 - PROCESS-NAME,agy,Claude专线
1384 - DOMAIN,daily-cloudcode-pa.googleapis.com,Claude专线
1385 - DOMAIN,aicode.googleapis.com,Claude专线
```

先后关系：

- 三条规则彼此相邻，顺序就是上面这个顺序。
- 它们在既有 AI/Gemini 精确域名规则之后。
- 泛 `google` 规则在第 1677 行：

```text
1677 - DOMAIN-KEYWORD,google,狗狗加速.com
```

所以这三条都排在泛 `google` 规则之前。

补充：配置文件第 132 行的 `+.googleapis.com` 位于 DNS `fake-ip-filter` 段，不是分流 `rules`，本次不作为分流证据。

## 2. 第 1 次 `agy` 调用

执行环境：8 个常见代理变量（大小写 `HTTP_PROXY` / `HTTPS_PROXY` / `ALL_PROXY` / `NO_PROXY`）都不存在；没有额外加任何代理变量。

执行命令：

```bash
~/.local/bin/agy --print="只回答 ok" --model gemini-4-neon-low --print-timeout 45s
```

结果：

- 退出码：`3`
- stdout：空字符串
- stderr 原文：

```text
[agy] print timeout after 45s with turn in progress; returning partial output
error: print timeout after 45s with the turn still in progress; the response is partial
AGY_ERROR: {"short_error":"print timeout after 45s with the turn still in progress; the response is partial","status":"DEADLINE_EXCEEDED","retryable":false,"reason":"print_timeout"}
```

对应日志：`~/.gemini/antigravity-cli/log/cli-20261201_225646.log`

## 3. 第 1 次调用日志

`daily-cloudcode-pa.googleapis.com` 的前置接口有请求记录：

```text
I1201 22:56:49.682037    1056 http_helpers.go:811] URL: https://daily-cloudcode-pa.googleapis.com/v1internal:loadCodeAssist Trace: 0x5f2ebbcfa72507ba
I1201 22:56:51.065162    1090 http_helpers.go:811] URL: https://daily-cloudcode-pa.googleapis.com/v1internal:fetchAvailableModels Trace: 0xfd3433af9c069a6b
I1201 22:56:52.046555    1156 http_helpers.go:811] URL: https://daily-cloudcode-pa.googleapis.com/v1internal:loadCodeAssist Trace: 0x9cfc33ada0548a4f
I1201 22:56:53.222596    1181 http_helpers.go:811] URL: https://daily-cloudcode-pa.googleapis.com/v1internal:loadCodeAssist Trace: 0xdd5a53738cc36be5
```

`aicode.googleapis.com` 的 `fetchConfig` 结果是超时，不是 403：

```text
W1201 22:56:52.999377    1132 aicode_fallback.go:117] AICode request for fetch_config failed (failed to make AI Code FetchConfig request: Get "https://aicode.googleapis.com/v1alpha:fetchConfig": context deadline exceeded); falling back to CCPA
I1201 22:56:53.000143     192 http_helpers.go:108] UseAICodeMendel routing switch changed: false -> true
I1201 22:56:53.000157     192 code_assist_client.go:515] ShadowCallAICodeFetchLicenses switch changed: false -> true
```

`fetchLicenses` 只出现上面这个开关切换记录；日志里没有实际的 `fetchLicenses` URL、返回码或返回内容，所以它的结果查不到。

`daily-cloudcode-pa.googleapis.com` 的 `streamGenerateContent?alt=sse`：整份日志没有出现这一行，因此没有成功返回证据。21:49 成功时日志里会有带 `ResponseID` 的 `streamGenerateContent?alt=sse` 行，这次没有。

`detected_location` / `Detected location`：整份日志没有出现，值查不到。

本次超时前的其他关键行：

```text
I1201 22:56:53.054403       1 conversation_manager.go:1081] Forwarding user message to conversation 58c080a8-d2d1-4863-9b1b-fc1f85527657 (items=1, media=0)
I1201 22:56:53.054426       1 server.go:1887] Sending user message to conversation 58c080a8-d2d1-4863-9b1b-fc1f85527657 (items=1, media=0)
I1201 22:57:16.535077     102 mcp_manager.go:1017] MCP: 1 server(s) still connecting after 30s: codegraph
W1201 22:57:38.084755       1 poll.go:182] Print mode: print timeout after 45s with turn in progress after 1732 polls (printed=0)
```

## 4. 第 2 次 `agy` 调用

因为第 1 次失败，按授权执行了第 2 次，命令完全相同：

```bash
~/.local/bin/agy --print="只回答 ok" --model gemini-4-neon-low --print-timeout 45s
```

结果：

- 退出码：`3`
- stdout：空字符串
- stderr：与第 1 次相同，原文如下：

```text
[agy] print timeout after 45s with turn in progress; returning partial output
error: print timeout after 45s with the turn still in progress; the response is partial
AGY_ERROR: {"short_error":"print timeout after 45s with the turn still in progress; the response is partial","status":"DEADLINE_EXCEEDED","retryable":false,"reason":"print_timeout"}
```

对应日志：`~/.gemini/antigravity-cli/log/cli-20261201_225800.log`

第 2 次日志关键事实：

```text
I1201 22:58:02.174098    1084 http_helpers.go:811] URL: https://daily-cloudcode-pa.googleapis.com/v1internal:loadCodeAssist Trace: 0x6bb2e55d7614e1c0
I1201 22:58:03.582352    1086 http_helpers.go:811] URL: https://daily-cloudcode-pa.googleapis.com/v1internal:fetchAvailableModels Trace: 0xdae7387372de2b7a
I1201 22:58:04.609919     993 http_helpers.go:811] URL: https://daily-cloudcode-pa.googleapis.com/v1internal:loadCodeAssist Trace: 0x8bc323b9ce8b6c09
W1201 22:58:05.566492    1131 aicode_fallback.go:117] AICode request for fetch_config failed (failed to make AI Code FetchConfig request: Get "https://aicode.googleapis.com/v1alpha:fetchConfig": context deadline exceeded); falling back to CCPA
I1201 22:58:05.567161     242 code_assist_client.go:515] ShadowCallAICodeFetchLicenses switch changed: false -> true
I1201 22:58:05.640646       1 server.go:1887] Sending user message to conversation 0ba05d8c-e3f0-4fa8-9631-cdfb07e7f544 (items=1, media=0)
I1201 22:58:05.762619    1118 http_helpers.go:811] URL: https://daily-cloudcode-pa.googleapis.com/v1internal:loadCodeAssist Trace: 0xeea5bdd34f89475d
I1201 22:58:30.582274     106 mcp_manager.go:1017] MCP: 1 server(s) still connecting after 30s: codegraph
W1201 22:58:50.657793       1 poll.go:182] Print mode: print timeout after 45s with turn in progress after 1732 polls (printed=0)
```

第 2 次同样：

- `fetchConfig` 是 `context deadline exceeded`，不是 403。
- 没有实际 `fetchLicenses` 结果可查。
- 没有 `streamGenerateContent?alt=sse` 记录，没有成功证据。
- 没有 `detected_location` / `Detected location`。

## 5. 与 21:49 成功调用对比

21:49 对应日志：`~/.gemini/antigravity-cli/log/cli-20261201_214927.log`

| 项目 | 21:49 成功调用 | 本次 22:56 / 22:58 两次调用 |
| --- | --- | --- |
| `aicode.googleapis.com` `fetchConfig` | 超时：`context deadline exceeded`，随后 fallback 到 CCPA | 同样超时：`context deadline exceeded`，随后 fallback 到 CCPA |
| `aicode.googleapis.com` `fetchLicenses` | 只看到 `ShadowCallAICodeFetchLicenses` 开关切换，没有实际请求结果 | 同样只有开关切换，没有实际请求结果 |
| `Detected location` / `detected_location` | 未出现 | 未出现 |
| `daily-cloudcode-pa.googleapis.com` `streamGenerateContent` | 21:49:39 出现，且带 `ResponseID`，随后 CLI 正常收尾 | 两次都没有出现该行，没有成功证据 |
| 最终命令结果 | 退出码 0，stdout 为 `ok` | 两次都是退出码 3，stdout 为空，45 秒超时 |

21:49 的关键成功行：

```text
I1201 21:49:39.671916    3132 http_helpers.go:811] URL: https://daily-cloudcode-pa.googleapis.com/v1internal:streamGenerateContent?alt=sse Trace: 0xa4f43e28f2cd931d ResponseID: grEPa5blJf6lodAP786skQI
```

本次两次都没有对应的 `streamGenerateContent` 行。

一个重要干扰因素：本次两次日志都出现 `MCP: 1 server(s) still connecting after 30s: codegraph`，而 21:49 日志没有这个记录；本次调用可能在真正发起/完成生成请求前就被本地 MCP 连接问题拖住。因此，这次能确认“ Neon 调用没通”，但不能仅凭这两次超时断定是专线规则没生效或专线出口不通。

查不到 / 不能证明的部分：

- 代理软件没有可用的逐连接命中日志；本次也没有调用控制接口，所以无法直接证明这两个域名的连接实际命中了哪条规则、使用了哪个策略组。
- 运行配置文件能证明规则已写入并排在泛 `google` 前；不能单独证明内核在每条连接上实际按该规则转发。
- 日志没有写本次谷歌识别地区，因此地区结果未知。
