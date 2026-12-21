#!/usr/bin/env bash
set -euo pipefail
WORKDIR="${1:-$PWD}"
cd "$WORKDIR"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
REPO="$HOME/agent-work/pub-sandadmin"
if [ -d "$REPO/.git" ]; then
  git -C "$REPO" fetch origin main release/1x-sandai-ready-1219 2>&1 || true
fi
START=$(date +%s)
set +e
"$CODEX" exec --skip-git-repo-check --model gpt-6.3-astra -c model_reasoning_effort=high --sandbox read-only -C "$REPO" -o raw_astra.md - < prompt.md
RC=$?
set -e
END=$(date +%s)
{
  echo "# Astra 6.3 最终复审放行报告（PR #235 -> main）"
  echo ""
  echo "- 模型：gpt-6.3-astra (high, read-only) | RC=$RC | 耗时=$((END - START))s"
  echo ""
  if [ -s raw_astra.md ]; then
    cat raw_astra.md
  else
    echo "ERROR: raw_astra.md empty (RC=$RC)"
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > RESULT.md
rm -f raw_astra.md
echo "=== RUN COMPLETE ==="
