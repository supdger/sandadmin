# agy-proxy-diag-1201 只读诊断结果

结论：上午后台任务失败，不能简单归因于“没设代理环境变量”。我当前就在同一个 launchd 队列拉起的工作目录和进程环境里，8 个代理变量都没设，`agy` 最小请求却成功了；这台机器现在有 Clash Verge/mihomo 的 TUN fake-ip 接管，代理变量不是当前成功的必要条件。上午失败的直接证据是 Google 侧把出口识别成了 `CN`；`agy` 实际关键域名是 `daily-cloudcode-pa.googleapis.com`，还会访问 `aicode.googleapis.com`，而现有分流只把 `generativelanguage.googleapis.com` 固定到 AI 专线，没有给前两个域名做同样固定。建议把 `daily-cloudcode-pa.googleapis.com` 和 `aicode.googleapis.com` 加到与 `generativelanguage.googleapis.com` 相同的 AI 专线规则中，放在泛 `google` 规则之前；如需给后台任务补兜底环境变量，首选 `HTTPS_PROXY=http://127.0.0.1:7897`（必要时再补 `HTTP_PROXY` 同值），但这只是 TUN 失效时的兜底，不能替代修正分流出口。

## 1. 本会话进程环境里的代理变量

本会话本身就是 launchd `com.assistant.queue` 拉起的队列任务环境；在其 shell 子进程里检查结果：

| 变量 | 状态 |
| --- | --- |
| `HTTP_PROXY` | 未设置 |
| `HTTPS_PROXY` | 未设置 |
| `ALL_PROXY` | 未设置 |
| `NO_PROXY` | 未设置 |
| `http_proxy` | 未设置 |
| `https_proxy` | 未设置 |
| `all_proxy` | 未设置 |
| `no_proxy` | 未设置 |

## 2. 用户登录 shell 配置

检查结果：

| 文件 | 是否存在 | 是否发现这些代理变量的有效赋值 |
| --- | --- | --- |
| `~/.zshrc` | 存在 | 未发现 |
| `~/.zprofile` | 存在 | 未发现 |
| `~/.zshenv` | 不存在 | 不适用 |
| `~/.bash_profile` | 存在 | 未发现 |

`com.assistant.queue` 用 `/bin/bash -lc` 启动；按上述结果，登录 shell 配置本身也不会注入这些代理变量。

## 3. 系统层代理与 TUN 状态

`scutil --proxy` 的关键状态：

```text
FTPPassive: 1
HTTPEnable: 0
HTTPSEnable: 0
ProxyAutoConfigEnable: 0
SOCKSEnable: 0
```

`HTTPUser` / `HTTPSUser` 键存在但对应代理并未启用，值不列出。系统 HTTP/HTTPS/SOCKS/PAC 代理均是关闭状态。

网络接口与路由结论：

- 有 5 个 `utun` 接口处于 UP；其中 `utun4` 有 IPv4。
- IPv4 默认路由仍走 `en0` / `en1`，不是默认路由直接走 `utun`。
- 但路由表中有 9 条 `utun4` 相关 IPv4 策略/大段路由，并存在 `198.18.0.1` 这类 fake-ip 特征；判断为 Clash Verge/mihomo 的 TUN fake-ip 增强模式正在使用。
- `route get` 对 `daily-cloudcode-pa.googleapis.com` 和 `generativelanguage.googleapis.com` 均显示出口接口为 `utun4`。
- Clash Verge/mihomo 进程从 2026-12-01 05:15 左右持续运行到本次检查时；生成的运行配置中 `mode: rule`、TUN `enable: true`、`enhanced-mode: fake-ip`。
- 本机 mixed 代理端口 `127.0.0.1:7897` 可连接；单独的 7898/7899 未监听。

## 4. launchd 配置

`~/Library/LaunchAgents/com.assistant.queue.plist` 存在。

事实：

- 没有 `EnvironmentVariables` 键，因此没有通过 launchd 注入任何代理变量。
- `ProgramArguments` 是：`/bin/bash -lc 'bash ~/agent-work/assistant/qwatch.sh'`。
- `RunAtLoad: true`，`StartInterval: 300`。
- 未配置 `StandardOutPath` / `StandardErrorPath`。

## 5. `agy` 实际请求域名与规则对照

查过的位置：

- `agy --help`：没有接口域名。
- `~/Library/Logs/Antigravity/main.log` 与 `language_server.log`。
- `~/.gemini/antigravity-cli/log/cli-20261201_090158.log`、`cli-20261201_182330.log`、`cli-20261201_214927.log`。
- `~/Library/Application Support/Antigravity*/User/settings.json`、`globalStorage/storage.json`：未命中相关端点配置。
- `~/.antigravity-ide/argv.json`：无端点。
- `~/.config/antigravity`、`~/.config/agy`、`~/.antigravity`：不存在。

读到的域名：

| 域名 | 证据与用途判断 |
| --- | --- |
| `daily-cloudcode-pa.googleapis.com` | `agy` CLI 日志中实际访问 `loadCodeAssist`、`fetchAvailableModels`、`streamGenerateContent?alt=sse`；这是 Neon 生成请求的关键域名 |
| `aicode.googleapis.com` | `agy` CLI 日志中访问 `fetchLicenses` / `fetchConfig`；上午这里明确返回“Detected location: CN” |
| `generativelanguage.googleapis.com` | Antigravity IDE 启动参数中的 `--api_server_url`；本次检查的 `agy` CLI 日志里没有看到它承担 `streamGenerateContent` |
| `storage.googleapis.com` | Antigravity 更新包下载，不是 Neon 生成接口 |
| `jetski-webchannel.googleapis.com` | 远程控制相关配置值，不是本次 Neon 生成接口 |

现有 Clash 运行配置对照：

- 分流规则中已有 `generativelanguage.googleapis.com` 的精确域名规则，指向现有 AI 专线组。
- 没有 `daily-cloudcode-pa.googleapis.com` 的精确/后缀分流规则。
- 没有 `aicode.googleapis.com` 的精确/后缀分流规则。
- `+.googleapis.com` 出现在 DNS `fake-ip-filter` 段，不是分流 `rules` 规则；不能把它当作“已经走 AI 专线”的证据。
- 后面存在泛 `google` 关键字规则；因此这两个缺失域名至少没有被固定到与 `generativelanguage.googleapis.com` 相同的专线出口。

## 6. 第 1 次 `agy` 最小调用

在当前环境原样执行，没有临时加任何代理变量：

```bash
~/.local/bin/agy --print="只回答 ok" --model gemini-4-neon-low --print-timeout 45s
```

结果：

- 成功。
- 退出码：`0`。
- stdout 原文：`ok`。
- 无错误原文。
- stdout 本身未打印 token 统计；从本次 CLI transcript 读到：`input_tokens=22224`、`output_tokens=14`、`cache_read_tokens=0`。未看到单独 `total_tokens` 字段；按这两项相加是 22238。输入 token 高是 CLI 自带系统/工具上下文，不是“ok”本身消耗。

本次日志还显示实际生成请求打到：

```text
https://daily-cloudcode-pa.googleapis.com/v1internal:streamGenerateContent?alt=sse
```

## 7. 第 2 次 `agy` 调用

未执行。

原因：第 1 次已经成功，不满足“仅当第 1 次失败才做第 2 次”的授权条件。因此没有测试临时 `HTTPS_PROXY` / `HTTP_PROXY` / `ALL_PROXY` 指向 `127.0.0.1:7897` 的对照调用。

## 8. 18:23 成功任务的调用方式

目录：`~/agent-work/grokbot/goal-pilot-neon-audit-1201/`。

`run.sh` 原文要点：

```bash
exec /Users/supdger/.local/bin/agy \
  --sandbox \
  --model gemini-4-neon-medium \
  --dangerously-skip-permissions \
  --print="$(cat PROMPT.md)" \
  >> run.log 2>&1
```

事实结论：

- `run.sh` 本身没有设置 `HTTP_PROXY`、`HTTPS_PROXY`、`ALL_PROXY`、`NO_PROXY` 或小写形式。
- `run.log` 显示 2026-12-01 18:23:30 开始，18:35 左右产出审校结果。
- 对应 `agy` CLI transcript 里 `gemini-4-neon-medium` 多次 `DONE`，token 非 0；例如第一段为 `input_tokens=23580`、`output_tokens=607`，后续还有带 cache read 的调用。
- 没有文件记录当时父 shell 是否手工临时 export 过代理变量；所以不能凭文件完全排除“人工 shell 里临时设置过”。但本次第 6 节已经在同类队列环境、无代理变量的情况下用 `gemini-4-neon-low` 成功，说明代理环境变量不是必要条件。

## 补充判断：上午与晚间差在哪

上午 09:02 的 `agy` CLI 日志有三条关键证据：

1. `aicode.googleapis.com` 返回：`Your location is not eligible for this service at this time. Detected location: CN.`
2. 同一日志中重复出现 `detected_location: CN`。
3. 最终生成失败：`FAILED_PRECONDITION (code 400): User location is not supported for the API use.`，token 全 0。

晚间 18:23 与本次 21:49 的日志则显示 `daily-cloudcode-pa.googleapis.com/v1internal:streamGenerateContent?alt=sse` 成功返回。两时段 `agy` 的关键端点相同，队列环境也都没有代理变量；差异更像是当时 TUN 分流后的实际出口/规则命中结果不同，而不是 launchd 少了一个代理变量。

建议的人工处理方向（本次未执行）：

```text
DOMAIN,daily-cloudcode-pa.googleapis.com,<与 generativelanguage.googleapis.com 相同的 AI 专线组>
DOMAIN,aicode.googleapis.com,<与 generativelanguage.googleapis.com 相同的 AI 专线组>
```

如果要给后台任务再补一层兜底，建议在 launchd 或任务执行命令前加：

```bash
HTTPS_PROXY=http://127.0.0.1:7897
HTTP_PROXY=http://127.0.0.1:7897
```

这层兜底只在本地 mixed 代理端口可用时有意义；若分流仍把域名送到不支持地区出口，仅加环境变量仍然救不了。
