#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"

CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
SRC="$HOME/agent-work/assistant/fable52-sand-spatial-oa-design-1215/fable_work/raw_fable.md"

if [ ! -s "$SRC" ]; then
  {
    echo "# Astra 6.3 独立深审失败"
    echo ""
    echo "未找到更新后的 Fable v2 文件：$SRC"
    echo "=== RUN COMPLETE ==="
  } > RESULT.md
  exit 0
fi

cp "$SRC" fable_v2.md
START_TS=$(date +%s)
"$CODEX" exec --skip-git-repo-check --model gpt-6.3-astra -c model_reasoning_effort=high --sandbox read-only -o raw_astra.md - < task.md > log_astra.txt 2>&1
RC=$?
ELAPSED=$(( $(date +%s) - START_TS ))
SIZE=$(wc -c < raw_astra.md 2>/dev/null || echo 0)

{
  echo "# sand-spatial + sand-oa 一期设计 v2（Astra 6.3 独立深审）"
  echo ""
  echo "- 模型：gpt-6.3-astra (high, ChatGPT CLI read-only)"
  echo "- 退出码：${RC} | 耗时：${ELAPSED}s | 产文字节：${SIZE}"
  echo "- 审校源文件：fable_v2.md（$(wc -l < fable_v2.md) 行，$(wc -c < fable_v2.md) 字节）"
  echo ""
  echo "---"
  echo ""
  if [ -s raw_astra.md ]; then
    cat raw_astra.md
  else
    echo "（raw_astra.md 为空，附 log_astra.txt 末尾 60 行）"
    tail -n 60 log_astra.txt 2>/dev/null || true
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > RESULT.md
