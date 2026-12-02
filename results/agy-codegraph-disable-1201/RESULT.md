已停掉 Antigravity 的 codegraph MCP：只从 `~/.gemini/config/mcp_config.json` 删除了 `mcpServers.codegraph`，其他 MCP 配置未改。备份在 `~/.gemini/config/mcp_config.json.bak-1201-codegraph`，备份 sha256 与原文件相同。三次 Neon 复测全部通过，退出码均为 0，stdout 均为 `ok`。三次总耗时分别为 18.584 秒、17.210 秒、13.837 秒。

## 配置变更明细

- 报告生成时间：2026-12-02 00:04:58 PST；配置修改先于三次复测完成。
- 唯一修改的配置文件：`~/.gemini/config/mcp_config.json`
- 备份文件：`~/.gemini/config/mcp_config.json.bak-1201-codegraph`
- 原文件 sha256：`9c931ba610cf552f5c7a7a6bb0bc936776c64213275598b02ee1b1add8c29fad`
- 备份文件 sha256：`9c931ba610cf552f5c7a7a6bb0bc936776c64213275598b02ee1b1add8c29fad`
- 修改后文件 sha256：`248c55514b2d5080c95afeaca4c8cfc1de287dbd80c1c58d319726b90bc43fd4`
- 删除路径：`mcpServers.codegraph`
- 删除后保留的 MCP 服务键：`tavily`
- 被删除项已保存到工作目录：`removed-codegraph.json`；其中未输出疑似密钥值。

写回前用 Python `json` 模块完成以下校验：

1. 原文件可正常解析；
2. 新内容可正常解析；
3. `mcpServers` 中除 `codegraph` 外的每个服务逐项与原文件相等；
4. 顶层除 `mcpServers` 外的内容逐项与原文件相等；
5. 写回后重新读取并解析，结果与写回前构造的对象一致。

## 恢复办法

如需恢复本次删除前的配置，执行这一条命令：

```bash
cp ~/.gemini/config/mcp_config.json.bak-1201-codegraph ~/.gemini/config/mcp_config.json
```

## Neon 复测明细

复测命令按任务要求执行，共三次，未额外多调：

```bash
~/.local/bin/agy --print="只回答 ok" --model gemini-4-neon-low --print-timeout 60s
```

外层记录脚本另设 75 秒保护性超时；三次均未触发该外层超时。第一次与第二次之间、第二次与第三次之间均在结束后再间隔约 20 秒。

| 次数 | 退出码 | stdout | 总耗时 | 对应日志 |
| --- | ---: | --- | ---: | --- |
| 1 | 0 | `ok\n` | 18.584 秒 | `cli-20261202_000138.log` |
| 2 | 0 | `ok\n` | 17.210 秒 | `cli-20261202_000214.log` |
| 3 | 0 | `ok\n` | 13.837 秒 | `cli-20261202_000252.log` |

三次 stderr 均为空。

## 日志关键词检查

| 次数 | `streamGenerateContent` | `still connecting` | `Detected location` | `Failed to append MCP servers` |
| --- | ---: | ---: | ---: | ---: |
| 1 | 1 次 | 0 次 | 0 次 | 0 次 |
| 2 | 1 次 | 0 次 | 0 次 | 0 次 |
| 3 | 1 次 | 0 次 | 0 次 | 0 次 |

结论：三次都进入了 `streamGenerateContent`；没有出现 `still connecting`，也没有出现 `Failed to append MCP servers`。三次复测没有失败项，因此未再做任何额外配置改动。

## 工作目录证据文件

- `removed-codegraph.json`：被删除的 codegraph 配置项，疑似密钥值按规则脱敏。
- `neon-retest-results.json`：三次调用的结构化记录。
- `neon-run-1.stdout.txt`、`neon-run-2.stdout.txt`、`neon-run-3.stdout.txt`：三次 stdout。
- `neon-run-1.stderr.txt`、`neon-run-2.stderr.txt`、`neon-run-3.stderr.txt`：三次 stderr，均为空文件。
- `.mcp-edit-report.json`：本次配置删除与校验的摘要。
