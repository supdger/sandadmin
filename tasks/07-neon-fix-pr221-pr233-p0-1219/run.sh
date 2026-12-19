#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
AGY="$HOME/.local/bin/agy"
TASK_DIR="$(pwd)"
Q="$HOME/agent-work/assistant/q"

cp -f "$Q/results/04-astra63-audit-pr221-1218/RESULT.md" "$TASK_DIR/astra-pr221.md" 2>/dev/null || true
cp -f "$Q/results/06-carbon-security-audit-sandai-setup-1219/RESULT.md" "$TASK_DIR/carbon-pr223-pr233.md" 2>/dev/null || true

rm -rf "$TASK_DIR/repo"
gh repo clone "supdger/sandadmin" "$TASK_DIR/repo" > "$TASK_DIR/clone.log" 2>&1 || {
  echo "# Neon 修复 #221 + #233 失败（clone 失败）" > "$TASK_DIR/RESULT.md"
  tail -n 40 "$TASK_DIR/clone.log" >> "$TASK_DIR/RESULT.md"
  echo "=== RUN COMPLETE ===" >> "$TASK_DIR/RESULT.md"
  echo "=== RUN COMPLETE ==="
  exit 1
}

cd "$TASK_DIR/repo" || exit 1
git fetch origin main refactor/1x-webman-host-and-plugin-1218 feat/1x-web-install-wizard-1219 >> "$TASK_DIR/clone.log" 2>&1
git checkout -B refactor/1x-webman-host-and-plugin-1218 origin/refactor/1x-webman-host-and-plugin-1218 >> "$TASK_DIR/clone.log" 2>&1

START=$(date +%s)
echo "[$(date)] Starting Antigravity Neon (gemini-4-neon-medium) fix for #221 + #233"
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
  echo "# Antigravity Neon 修复报告（PR #221 + PR #233 P0/P1）"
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
