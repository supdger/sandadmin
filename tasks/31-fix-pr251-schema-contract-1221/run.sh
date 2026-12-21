#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
DEVIN="/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin"
TASK_DIR="$(pwd)"
rm -rf "$TASK_DIR/repo"
gh repo clone supdger/sandadmin "$TASK_DIR/repo" -- --depth=50 > "$TASK_DIR/clone.log" 2>&1
cd "$TASK_DIR/repo" || exit 1
git fetch origin feat/1x-n01-lifecycle-db-schema-1221 >> "$TASK_DIR/clone.log" 2>&1
git checkout -B feat/1x-n01-lifecycle-db-schema-1221 origin/feat/1x-n01-lifecycle-db-schema-1221 >> "$TASK_DIR/clone.log" 2>&1
"$DEVIN" --permission-mode dangerous --model swe-2-high -p "$(cat "$TASK_DIR/task.md")" > "$TASK_DIR/out.md" 2> "$TASK_DIR/err.log"
EC=$?
{
  echo "# 31-fix-pr251-schema-contract-1221"
  echo "exit_code: $EC"
  echo ""
  cat "$TASK_DIR/out.md"
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
rm -rf "$TASK_DIR/repo" "$TASK_DIR/clone.log" "$TASK_DIR/out.md" "$TASK_DIR/err.log"
exit 0
