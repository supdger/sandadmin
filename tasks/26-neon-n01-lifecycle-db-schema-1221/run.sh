#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
AGY="$HOME/.local/bin/agy"
REPO="supdger/sandadmin"
TASK_DIR="$(pwd)"

# Merge N00 (#249) into main first if still OPEN so Wave 2 branches off frozen N00 on main
PR249_STATE="$(gh pr view 249 --repo "$REPO" --json state -q .state 2>/dev/null || true)"
if [ "$PR249_STATE" = "OPEN" ]; then
  echo "[$(date)] Merging approved green N00 PR #249 into main..."
  gh pr merge 249 --repo "$REPO" --squash || true
fi
rm -rf "$TASK_DIR/repo"
gh repo clone "$REPO" "$TASK_DIR/repo" -- --depth=50 > "$TASK_DIR/clone.log" 2>&1 || {
  echo "# 26-neon-n01-lifecycle-db-schema-1221 失败（clone 失败）" > "$TASK_DIR/RESULT.md"
  tail -n 40 "$TASK_DIR/clone.log" >> "$TASK_DIR/RESULT.md"
  echo "=== RUN COMPLETE ===" >> "$TASK_DIR/RESULT.md"
  rm -rf "$TASK_DIR/repo" "$TASK_DIR/clone.log"
  exit 1
}

cd "$TASK_DIR/repo" || exit 1
BASE_REF="origin/main"
if [ ! -f "server/plugin/sandadmin/contract/kernel-api-surface.json" ]; then
  git fetch origin feat/1x-n00-plugin-lifecycle-contract-freeze-1221 >> "$TASK_DIR/clone.log" 2>&1 || true
  if git rev-parse --verify origin/feat/1x-n00-plugin-lifecycle-contract-freeze-1221 >/dev/null 2>&1; then
    BASE_REF="origin/feat/1x-n00-plugin-lifecycle-contract-freeze-1221"
  fi
fi
git checkout -B "feat/1x-n01-lifecycle-db-schema-1221" "$BASE_REF" >> "$TASK_DIR/clone.log" 2>&1

START=$(date +%s)
echo "[$(date)] Starting Neon (gemini-4-neon-medium) 26-neon-n01-lifecycle-db-schema-1221 from $BASE_REF"
"$AGY" \
  --model gemini-4-neon-medium \
  --mode auto \
  --dangerously-skip-permissions \
  --print "$(cat "$TASK_DIR/task.md")" \
  --print-timeout 0s \
  > "$TASK_DIR/neon-output.md" 2> "$TASK_DIR/neon-stderr.log"
RC=$?
END=$(date +%s)
echo "[$(date)] NEON_EXIT rc=$RC elapsed=$((END - START))s"

HEAD_SHA="$(git rev-parse --short HEAD 2>/dev/null || true)"
PR_URL="$(gh pr view "feat/1x-n01-lifecycle-db-schema-1221" --json url -q .url 2>/dev/null || true)"

{
  echo "# 26-neon-n01-lifecycle-db-schema-1221 执行结果"
  echo ""
  echo "- 模型：gemini-4-neon-medium | 退出码：$RC | 耗时：$((END - START))s | 基线：$BASE_REF"
  echo "- 分支：feat/1x-n01-lifecycle-db-schema-1221（HEAD: ${HEAD_SHA:-unknown}）"
  echo "- PR：${PR_URL:-未检测到PR}"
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

cd "$TASK_DIR"
rm -rf "$TASK_DIR/repo" "$TASK_DIR/clone.log" "$TASK_DIR/neon-output.md" "$TASK_DIR/neon-stderr.log"
echo "=== RUN COMPLETE ==="
