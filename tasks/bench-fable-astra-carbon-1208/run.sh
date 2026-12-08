#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"

CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
DEVIN="/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin"
AGY="$HOME/.local/bin/agy"

"$CODEX" exec --skip-git-repo-check --model gpt-6.2-astra -c model_reasoning_effort=medium --sandbox read-only -o raw_astra.md - < exam.md > log_astra.txt 2>&1 &
PID_ASTRA=$!

"$AGY" --print="$(cat exam.md)" --model gemini-4-carbon-medium --print-timeout 180s > raw_carbon.md 2> log_carbon.txt &
PID_CARBON=$!

mkdir -p fable_work
cp exam.md fable_work/exam.md
cat <<'FEOF' > fable_work/prompt.md
阅读当前目录的 exam.md，按其全部要求完成第一部分和第二部分作答，直接把完整中文 Markdown 报告写入当前目录的 raw_fable.md，严禁搜索或访问其他目录、严禁运行其他命令，写完立即结束。
FEOF
(cd fable_work && "$DEVIN" --model claude-fable-5-2-medium --permission-mode dangerous --respect-workspace-trust false -p --prompt-file prompt.md > ../log_fable.txt 2>&1) &
PID_FABLE=$!

wait $PID_ASTRA; RC_ASTRA=$?
wait $PID_CARBON; RC_CARBON=$?
wait $PID_FABLE; RC_FABLE=$?
cp fable_work/raw_fable.md raw_fable.md 2>/dev/null || true

{
  echo "# Fable 5.2 / Astra 6.2 / Carbon 审计与契约盲测原始答卷"
  echo ""
  echo "- Astra 6.2 rc=$RC_ASTRA size=$(wc -c < raw_astra.md 2>/dev/null || echo 0)"
  echo "- Carbon rc=$RC_CARBON size=$(wc -c < raw_carbon.md 2>/dev/null || echo 0)"
  echo "- Fable 5.2 rc=$RC_FABLE size=$(wc -c < raw_fable.md 2>/dev/null || echo 0)"
  echo ""
  echo "---"
  echo "## 答卷 X（Astra 6.2）"
  echo ""
  cat raw_astra.md 2>/dev/null || echo "(empty)"
  echo ""
  echo "---"
  echo "## 答卷 Y（Carbon）"
  echo ""
  cat raw_carbon.md 2>/dev/null || echo "(empty)"
  echo ""
  echo "---"
  echo "## 答卷 Z（Fable 5.2）"
  echo ""
  cat raw_fable.md 2>/dev/null || echo "(empty)"
  echo ""
  echo "=== RUN COMPLETE ==="
} > RESULT.md
