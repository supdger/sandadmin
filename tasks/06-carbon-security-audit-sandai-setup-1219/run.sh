#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
AGY="$HOME/.local/bin/agy"
REPO="$HOME/agent-work/pub-sandadmin"
TASK_DIR="$(pwd)"

if [ -d "$REPO/.git" ]; then
  git -C "$REPO" fetch origin main feat/sandai-core-engine-1218 feat/1x-web-install-wizard-1219 2>&1 || true
fi

cd "$REPO" || exit 1
START=$(date +%s)
MODEL="gemini-4-carbon-medium"
echo "[$(date)] Starting Antigravity Carbon ($MODEL) security audit in $REPO"
"$AGY" \
  --model "$MODEL" \
  --mode auto \
  --dangerously-skip-permissions \
  --print "$(cat "$TASK_DIR/prompt.md")" \
  --print-timeout 0s \
  > "$TASK_DIR/carbon-output.md" 2> "$TASK_DIR/carbon-stderr.log"
RC=$?

if [ "$RC" -ne 0 ] || [ ! -s "$TASK_DIR/carbon-output.md" ]; then
  echo "[$(date)] $MODEL returned rc=$RC, retrying once with gemini-4-neon-medium"
  MODEL="gemini-4-neon-medium"
  "$AGY" \
    --model "$MODEL" \
    --mode auto \
    --dangerously-skip-permissions \
    --print "$(cat "$TASK_DIR/prompt.md")" \
    --print-timeout 0s \
    > "$TASK_DIR/carbon-output.md" 2> "$TASK_DIR/carbon-stderr.log"
  RC=$?
fi
END=$(date +%s)

{
  echo "# Antigravity Carbon 独立安全深审报告（PR #223 + PR #233）"
  echo ""
  echo "- 模型：$MODEL | RC=$RC | 耗时=$((END - START))s"
  echo ""
  if [ -s "$TASK_DIR/carbon-output.md" ]; then
    cat "$TASK_DIR/carbon-output.md" | tail -c 120000
  else
    echo "ERROR: carbon-output.md empty (RC=$RC)"
    tail -n 60 "$TASK_DIR/carbon-stderr.log" 2>/dev/null || true
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"

rm -f "$TASK_DIR/carbon-output.md" "$TASK_DIR/carbon-stderr.log"
echo "=== RUN COMPLETE ==="
