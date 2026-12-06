只读小任务，只用免费 swe-2-1-high，不派子代理、不开会话。只许新建 `~/agent-work/assistant/tokens.sh` 和本目录 RESULT.md，不改别的文件。

目的：给老板算“本地 Devin 每个模型每天用了多少 token”，作为一周额度折算美元的底账。
1. 找出 Devin CLI / Devin.app 在本机存会话记录和 token 用量的位置（如 `~/.local/share/devin`、`~/Library/Application Support/Devin`、`~/.devin`、`~/.codeium`，以及 `~/agent-work/assistant/*/run.log`、`~/agent-work/agy-*` 里有没有 usage/tokens 字段）。也看 `devin --help` 有没有用量子命令。只读字段名和数字，跳过 token 凭据、key、cookie、password，绝不写进结果。
2. 写 `~/agent-work/assistant/tokens.sh`：按 日期 × 模型 汇总 输入 token、输出 token、缓存读、缓存写，参数是起止日期，输出 TSV。子代理（Fable、Opus 等）的用量要单独算到各自模型上。Antigravity（agy）和 ChatGPT CLI 如果本机有用量记录，也各列一行，查不到写“无记录”。
3. 跑一次，出 2026-11-29 到今天的表。

RESULT.md 首段四行以内写：数据存在哪、能不能分模型、最近 7 天各模型 token 合计；拿不到的直接写拿不到，不估不编。然后贴 TSV 和 tokens.sh 用法。最后一行输出 `=== RUN COMPLETE ===`。
