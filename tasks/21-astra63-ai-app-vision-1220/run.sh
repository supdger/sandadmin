#!/usr/bin/env bash
set -euo pipefail
WORKDIR="${1:-$PWD}"
cd "$WORKDIR"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
REPO="$HOME/agent-work/pub-sandadmin"

START=$(date +%s)
set +e
"$CODEX" exec --skip-git-repo-check --model gpt-6.3-astra -c model_reasoning_effort=high --sandbox read-only -C "$REPO" -o raw_astra.md - < "$WORKDIR/prompt.md"
RC=$?
set -e
END=$(date +%s)
{
  echo "# Astra 6.3 独立推演：基于工程造价与律序双案例的 AI 应用终局与架构畅想"
  echo ""
  echo "- 模型：gpt-6.3-astra (high, read-only) | RC=$RC | 耗时=$((END - START))s"
  echo ""
  echo "---"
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
