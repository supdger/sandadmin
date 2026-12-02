# agy-codegraph-disable-1201 停掉 Antigravity 的 codegraph MCP 并复测 Neon

你本身就是执行这项任务的会话，不许再开下级会话。不使用 Cursor。只用默认免费模型。不输出密码、token、Key、节点信息。

老板 2026-12-01 23:52 授权（原话“你该咋办咋办，这个我不懂”，针对助理的建议：只停 codegraph 这一项并留备份，停完再测三次 Neon）。

背景：`results/agy-neon-timeout-diag-1201` 查实 `~/.gemini/config/mcp_config.json` 里的 codegraph 项指向的程序缺内置 node，启动不了，agy 有时等它等到超时。

## 只允许改一个文件

`~/.gemini/config/mcp_config.json`

1. 先备份到同目录 `mcp_config.json.bak-1201-codegraph`（已存在就不覆盖，改用带时间的名字），记下原文件 sha256。
2. 用脚本（python3 的 json 模块）只删掉 codegraph 这一个键，其余键、值一个不动；写回前校验 JSON 合法、其余项和原来逐项相等。文件里若没有 codegraph 项，就不改，照实写。
3. 把删掉的那一项原文（隐去任何疑似密钥的值）存到工作目录 `removed-codegraph.json`，并在 RESULT.md 里写明恢复办法（一条 cp 命令）。

不改代理配置，不改 agy 其他配置，不动 `~/Documents/Codex/tools/codegraph` 里的文件，不重装任何东西。

## 复测

改完后依次调用三次，每次间隔约 20 秒：

```bash
~/.local/bin/agy --print="只回答 ok" --model gemini-4-neon-low --print-timeout 60s
```

每次记录退出码、stdout、总耗时，并看对应 `~/.gemini/antigravity-cli/log/` 最新日志里有没有 `streamGenerateContent`、`still connecting`、`Detected location`、`Failed to append MCP servers`。最多三次，不多调。

如果三次里有失败且日志显示与 MCP 无关，不要再改任何东西，照实写。

## RESULT.md

首段三四句大白话：停了没有、备份在哪、三次 Neon 各通没通、用了几秒。然后是明细。

最后一行输出：
=== RUN COMPLETE ===
