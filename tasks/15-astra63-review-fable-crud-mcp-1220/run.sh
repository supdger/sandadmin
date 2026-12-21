#!/usr/bin/env bash
set -euo pipefail
WORKDIR="${1:-$PWD}"
cd "$WORKDIR"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
REPO="$HOME/agent-work/pub-sandadmin"
Q="$HOME/agent-work/assistant/q"

cp -f "$Q/results/13-fable52-1x-crud-mcp-design-1220/RESULT.md" "$WORKDIR/fable-design.md"
if [ -d "$REPO/.git" ]; then
  git -C "$REPO" fetch origin main release/1x-sandai-ready-1219 2>&1 || true
fi

# 把 Fable 设计稿一并拼入发给 Codex 的 prompt，确保 read-only 沙箱内也能完整读取
{
  cat "$WORKDIR/prompt.md"
  echo ""
  echo "---"
  echo "# 附件：Fable 5.2 主设计稿全文（fable-design.md）"
  echo ""
  cat "$WORKDIR/fable-design.md"
} > "$WORKDIR/full-prompt.md"

START=$(date +%s)
set +e
"$CODEX" exec --skip-git-repo-check --model gpt-6.3-astra -c model_reasoning_effort=high --sandbox read-only -C "$REPO" -o raw_astra.md - < "$WORKDIR/full-prompt.md"
RC=$?
set -e
END=$(date +%s)
{
  echo "# Astra 6.3 独立深审与定案补全报告（1.x CRUD 开发 MCP）"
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
rm -f raw_astra.md full-prompt.md fable-design.md
echo "=== RUN COMPLETE ==="
