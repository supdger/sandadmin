# 125: Make dashboard task/process counter precise (real CLI tasks only, no Electron/helper sub-processes)
- Exclude Electron helpers, renderers, MCP children, and wrapper subshells from live-monitor.sh task counts.
- Count only real active CLI tasks: Devin Local (--prompt-file / --model), GPT CLI (codex exec), Antigravity CLI (agy --print=).
- Show exact task count and executor breakdown (plus active PR numbers when detectable) in the top banner.
