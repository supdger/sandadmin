#!/usr/bin/env bash
set -euo pipefail
WORKDIR="${1:-$PWD}"
cd "$WORKDIR"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
REPO="$HOME/agent-work/pub-sandadmin"

# Ensure local mirror is up to date with origin/main (read-only mirror refresh)
git -C "$REPO" fetch origin main >/dev/null 2>&1 || true
git -C "$REPO" checkout --detach origin/main >/dev/null 2>&1 || true

# Combine prompt + Fable 5.2 design doc into a single stdin payload so read-only Codex sandbox can read it without leaving REPO
{
  cat "$WORKDIR/prompt.md"
  echo ""
  echo "---"
  echo ""
  echo "# 附件：待审计的 Fable 5.2 模块一主设计稿（全文）"
  echo ""
  cat "$WORKDIR/fable_design.md"
} > "$WORKDIR/full_prompt.md"

START=$(date +%s)
set +e
"$CODEX" exec --skip-git-repo-check --model gpt-6.3-astra -c model_reasoning_effort=high --sandbox read-only -C "$REPO" -o raw_astra.md - < "$WORKDIR/full_prompt.md"
RC=$?
set -e
END=$(date +%s)
{
  echo "# SandAdmin 1.x 冲刺 100% 收口设计：Astra 6.3 独立深审与最终拆包定案"
  echo ""
  echo "- 模型：gpt-6.3-astra (high, read-only) | RC=$RC | 耗时=$((END - START))s"
  echo "- 审计对象：Fable 5.2 模块一设计稿（23-fable52-1x-sprint-plugin-lifecycle-and-4gates-design-1220）"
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
rm -f raw_astra.md "$WORKDIR/full_prompt.md"
echo "=== RUN COMPLETE ==="
