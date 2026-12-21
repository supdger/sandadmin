#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
AGY="$HOME/.local/bin/agy"
TASK_DIR="$(pwd)"

rm -rf "$TASK_DIR/repo"
gh repo clone "supdger/sandadmin" "$TASK_DIR/repo" > "$TASK_DIR/clone.log" 2>&1 || {
  echo "# Neon 修复 #235 最后 2 个 P1 失败（clone 失败）" > "$TASK_DIR/RESULT.md"
  tail -n 40 "$TASK_DIR/clone.log" >> "$TASK_DIR/RESULT.md"
  echo "=== RUN COMPLETE ===" >> "$TASK_DIR/RESULT.md"
  echo "=== RUN COMPLETE ==="
  exit 1
}

cd "$TASK_DIR/repo" || exit 1
git fetch origin main release/1x-sandai-ready-1219 >> "$TASK_DIR/clone.log" 2>&1
git checkout -B release/1x-sandai-ready-1219 origin/release/1x-sandai-ready-1219 >> "$TASK_DIR/clone.log" 2>&1

START=$(date +%s)
echo "[$(date)] Starting Antigravity Neon (gemini-4-neon-medium) fix for #235 final 2 P1 edge cases"
"$AGY" \
  --model gemini-4-neon-medium \
  --mode auto \
  --dangerously-skip-permissions \
  --print "$(cat "$TASK_DIR/prompt.md")" \
  --print-timeout 0s \
  > "$TASK_DIR/neon-output.md" 2> "$TASK_DIR/neon-stderr.log"
RC=$?
END=$(date +%s)

{
  echo "# Antigravity Neon 收口修复报告（PR #235 最后 2 个 P1）"
  echo ""
  echo "- 模型：gemini-4-neon-medium | RC=$RC | 耗时=$((END - START))s"
  echo ""
  if [ -s "$TASK_DIR/neon-output.md" ]; then
    cat "$TASK_DIR/neon-output.md" | tail -c 120000
  else
    echo "ERROR: neon-output.md empty (RC=$RC)"
    tail -n 60 "$TASK_DIR/neon-stderr.log" 2>/dev/null || true
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"

rm -rf "$TASK_DIR/repo" "$TASK_DIR/neon-output.md" "$TASK_DIR/neon-stderr.log" "$TASK_DIR/clone.log"
echo "=== RUN COMPLETE ==="
