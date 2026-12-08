#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
AGY="$HOME/.local/bin/agy"
REPO="supdger/sandadmin"
TASK_DIR="$(pwd)"
REFS_DIR="/tmp/neon-unify-step2-refs"

mkdir -p "$REFS_DIR"
cp "$TASK_DIR/astra-audit-report.md" "$REFS_DIR/astra-audit-report.md"
if [ -f "$HOME/agent-work/assistant/sol-step2-contract-1207/step2-core-contract.md" ]; then
  cp "$HOME/agent-work/assistant/sol-step2-contract-1207/step2-core-contract.md" "$REFS_DIR/step2-core-contract.md"
fi

rm -rf "$TASK_DIR/repo"
gh repo clone "$REPO" "$TASK_DIR/repo" > "$TASK_DIR/clone.log" 2>&1 || {
  echo "# Neon 整合收口第二步失败（clone 失败）" > "$TASK_DIR/RESULT.md"
  tail -n 40 "$TASK_DIR/clone.log" >> "$TASK_DIR/RESULT.md"
  echo "=== RUN COMPLETE ===" >> "$TASK_DIR/RESULT.md"
  exit 1
}

cd "$TASK_DIR/repo" || exit 1
git fetch origin main \
  feat/step2-idnode-b2-draft-1207 \
  feat/step2-migrator-consistency-1207 \
  feat/step2-b2-runtime-1207 \
  feat/step2-snowflake-lease-1207 \
  feat/step2-line4-legacy-id-writers \
  feat/step2-line3-cache-lock-1207 \
  feat/step2-line1-tls-conn-1207 \
  feat/step2-line5-dualdb-gates >> "$TASK_DIR/clone.log" 2>&1

git checkout -B feat/step2-unified-1208 origin/main >> "$TASK_DIR/clone.log" 2>&1

echo "[$(date)] Starting Neon (gemini-4-neon-medium) in $TASK_DIR/repo"
"$AGY" \
  --model gemini-4-neon-medium \
  --mode auto \
  --dangerously-skip-permissions \
  --print "$(cat "$TASK_DIR/task.md")" \
  --print-timeout 0s \
  > "$TASK_DIR/neon-output.md" 2> "$TASK_DIR/neon-stderr.log"
RC=$?
echo "[$(date)] NEON_EXIT rc=$RC"

PR_URL="$(gh pr list -R "$REPO" --head feat/step2-unified-1208 --json url --jq '.[0].url // empty' 2>/dev/null || true)"
HEAD_SHA="$(git rev-parse --short HEAD 2>/dev/null || true)"

{
  echo "# 第二步 8 张单 Neon 整合收口结果"
  echo ""
  echo "- 整合分支：feat/step2-unified-1208（HEAD: ${HEAD_SHA:-unknown}）"
  echo "- 整合 PR：${PR_URL:-未创建}"
  echo "- Neon 退出码：$RC"
  echo ""
  echo "## Neon 报告"
  echo ""
  cat "$TASK_DIR/neon-output.md" 2>/dev/null | tail -c 120000
  if [ "$RC" -ne 0 ]; then
    echo ""
    echo "## stderr 尾部"
    tail -n 60 "$TASK_DIR/neon-stderr.log" 2>/dev/null
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
echo "=== RUN COMPLETE ==="
