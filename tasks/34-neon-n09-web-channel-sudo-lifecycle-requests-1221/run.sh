#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
AGY="$HOME/.local/bin/agy"
REPO="supdger/sandadmin"
TASK_DIR="$(pwd)"

rm -rf "$TASK_DIR/repo"
gh repo clone "$REPO" "$TASK_DIR/repo" -- --depth=50 > "$TASK_DIR/clone.log" 2>&1

cd "$TASK_DIR/repo" || exit 1
BASE_REF="origin/main"
if [ ! -f "server/plugin/sandadmin/database/migrations/0079_plugin_lifecycle_ownership.php" ]; then
  git fetch origin feat/1x-n01-lifecycle-db-schema-1221 >> "$TASK_DIR/clone.log" 2>&1 || true
  if git rev-parse --verify "origin/feat/1x-n01-lifecycle-db-schema-1221" >/dev/null 2>&1; then
    BASE_REF="origin/feat/1x-n01-lifecycle-db-schema-1221"
  fi
fi
git checkout -B "feat/1x-n09-web-channel-sudo-lifecycle-requests-1221" "$BASE_REF" >> "$TASK_DIR/clone.log" 2>&1

"$AGY" \
  --model gemini-4-neon-medium \
  --mode auto \
  --dangerously-skip-permissions \
  --print "$(cat "$TASK_DIR/task.md")" \
  --print-timeout 0s \
  > "$TASK_DIR/neon-output.md" 2> "$TASK_DIR/neon-stderr.log"
EC=$?

{
  echo "# 34-neon-n09-web-channel-sudo-lifecycle-requests-1221"
  echo "exit_code: $EC"
  echo ""
  cat "$TASK_DIR/neon-output.md"
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"

rm -rf "$TASK_DIR/repo" "$TASK_DIR/clone.log" "$TASK_DIR/neon-output.md" "$TASK_DIR/neon-stderr.log"
exit 0
