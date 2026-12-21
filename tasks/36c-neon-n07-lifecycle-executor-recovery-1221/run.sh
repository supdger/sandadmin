#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
AGY="$HOME/.local/bin/agy"
REPO="supdger/sandadmin"
TASK_DIR="$(pwd)"

rm -rf "$TASK_DIR/repo"
gh repo clone "$REPO" "$TASK_DIR/repo" -- --depth=50 > "$TASK_DIR/clone.log" 2>&1

cd "$TASK_DIR/repo" || exit 1
git checkout -B "feat/1x-n07-lifecycle-executor-recovery-1221" "origin/main" >> "$TASK_DIR/clone.log" 2>&1

# 若前置 N01/N02/N03/N04/N05/N06 尚未合入 main，仅干净合入无冲突分支，遇冲突立刻 abort 保持工作区干净
for BR in   feat/1x-n01-lifecycle-db-schema-1221   feat/1x-n02-multi-ns-migrator-1221   feat/1x-n03-lifecycle-locks-leases-1221   feat/1x-n04-kernel-paths-dual-mode-1221   feat/1x-n05-contract-build-immutable-assembly-1221   feat/1x-n06-package-compat-supply-chain-1221; do
  git fetch origin "$BR" >> "$TASK_DIR/clone.log" 2>&1 || true
  if git rev-parse --verify "origin/$BR" >/dev/null 2>&1; then
    if ! git -c user.name="Assistant Bot" -c user.email="assistant@supdger.local" merge --no-edit "origin/$BR" >> "$TASK_DIR/clone.log" 2>&1; then
      echo "MERGE_CONFLICT_ABORTED: $BR" >> "$TASK_DIR/clone.log"
      git merge --abort >> "$TASK_DIR/clone.log" 2>&1 || true
    fi
  fi
done

"$AGY" \
  --model gemini-4-neon-medium \
  --mode auto \
  --dangerously-skip-permissions \
  --print "$(cat "$TASK_DIR/task.md")" \
  --print-timeout 0s \
  > "$TASK_DIR/neon-output.md" 2> "$TASK_DIR/neon-stderr.log"
EC=$?

{
  echo "# 36c-neon-n07-lifecycle-executor-recovery-1221"
  echo "exit_code: $EC"
  echo ""
  cat "$TASK_DIR/neon-output.md"
  if [ "$EC" -ne 0 ]; then
    echo ""
    echo "## stderr"
    tail -n 60 "$TASK_DIR/neon-stderr.log"
    echo ""
    echo "## clone/merge log"
    tail -n 40 "$TASK_DIR/clone.log"
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"

rm -rf "$TASK_DIR/repo" "$TASK_DIR/clone.log" "$TASK_DIR/neon-output.md" "$TASK_DIR/neon-stderr.log"
exit 0
