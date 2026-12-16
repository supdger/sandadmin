#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"

CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
DEVIN="/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin"
AGY="$HOME/.local/bin/agy"

# 严格串行：依次调用 Fable 5.2 -> Carbon -> Astra 6.3，绝不并行

# 1. Fable 5.2 (Devin Local)
mkdir -p fable_work
cp question.md fable_work/question.md
cat <<'FEOF' > fable_work/prompt.md
阅读当前目录的 question.md，严格按要求用简体中文给出你的独立专业回答，直接写入当前目录的 raw_fable.md，严禁搜索或访问其他目录、严禁调用任何子代理或运行其他命令，写完立即结束。
FEOF
(cd fable_work && "$DEVIN" --model claude-fable-5-2-medium --permission-mode dangerous --respect-workspace-trust false -p --prompt-file prompt.md > ../log_fable.txt 2>&1)
RC_FABLE=$?
cp fable_work/raw_fable.md raw_fable.md 2>/dev/null || true

# 2. Carbon (Antigravity CLI)
"$AGY" --print="$(cat question.md)" --model gemini-4-carbon-medium --print-timeout 180s > raw_carbon.md 2> log_carbon.txt
RC_CARBON=$?

# 3. Astra 6.3 (ChatGPT Codex CLI)
"$CODEX" exec --skip-git-repo-check --model gpt-6.3-astra -c model_reasoning_effort=medium --sandbox read-only -o raw_astra.md - < question.md > log_astra.txt 2>&1
RC_ASTRA=$?

{
  echo "# Bright Data 前置代理三模型串行独立咨询结果"
  echo ""
  echo "- Fable 5.2 rc=$RC_FABLE size=$(wc -c < raw_fable.md 2>/dev/null || echo 0)"
  echo "- Carbon rc=$RC_CARBON size=$(wc -c < raw_carbon.md 2>/dev/null || echo 0)"
  echo "- Astra 6.3 rc=$RC_ASTRA size=$(wc -c < raw_astra.md 2>/dev/null || echo 0)"
  echo ""
  echo "---"
  echo "## Fable 5.2 意见"
  echo ""
  cat raw_fable.md 2>/dev/null || echo "(empty)"
  echo ""
  echo "---"
  echo "## Carbon 意见"
  echo ""
  cat raw_carbon.md 2>/dev/null || echo "(empty)"
  echo ""
  echo "---"
  echo "## Astra 6.3 意见"
  echo ""
  cat raw_astra.md 2>/dev/null || echo "(empty)"
  echo ""
  echo "=== RUN COMPLETE ==="
} > RESULT.md
