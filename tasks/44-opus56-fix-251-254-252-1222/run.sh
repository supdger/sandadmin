#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
DEVIN="/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin"
REPO="supdger/sandadmin"
TASK_DIR="$(pwd)"
OPUS_MODEL="claude-opus-5-6-medium"

run_with_timeout() {
  local secs="$1"; shift
  python3 - "$secs" "$@" <<'PYT'
import subprocess, sys
secs = int(sys.argv[1])
cmd = sys.argv[2:]
try:
    r = subprocess.run(cmd, timeout=secs)
    sys.exit(r.returncode)
except subprocess.TimeoutExpired:
    sys.stderr.write(f"TIMEOUT after {secs}s\n")
    sys.exit(124)
PYT
}

echo "[$(date)] === Cloning $REPO ==="
rm -rf "$TASK_DIR/repo"
gh repo clone "$REPO" "$TASK_DIR/repo" > "$TASK_DIR/clone.log" 2>&1
CLONE_RC=$?
if [ "$CLONE_RC" -ne 0 ]; then
  {
    echo "# Opus 5.6 串行返修 #251/#254/#252 失败：克隆仓库失败 (rc=$CLONE_RC)"
    cat "$TASK_DIR/clone.log"
    echo "=== RUN COMPLETE ==="
  } > "$TASK_DIR/RESULT.md"
  exit 1
fi

# Verify exact Opus 5.6 model exists
if ! "$DEVIN" models 2>&1 | grep -q "claude-opus-5-6-medium"; then
  {
    echo "# Opus 5.6 串行返修中止：本机 Devin CLI 未找到 claude-opus-5-6-medium"
    "$DEVIN" models 2>&1 | grep -iE 'opus|claude' || true
    echo "=== RUN COMPLETE ==="
  } > "$TASK_DIR/RESULT.md"
  rm -rf "$TASK_DIR/repo"
  exit 1
fi

run_one_pr() {
  local pr_num="$1"
  local branch="$2"
  local prompt_file="$3"
  local merge_base_branch="${4:-}"

  echo "[$(date)] === Starting PR #${pr_num} (${branch}) with ${OPUS_MODEL} ==="
  git -C "$TASK_DIR/repo" fetch origin "$branch" >> "$TASK_DIR/git-${pr_num}.log" 2>&1
  git -C "$TASK_DIR/repo" checkout -B "$branch" "origin/${branch}" >> "$TASK_DIR/git-${pr_num}.log" 2>&1
  git -C "$TASK_DIR/repo" reset --hard "origin/${branch}" >> "$TASK_DIR/git-${pr_num}.log" 2>&1
  git -C "$TASK_DIR/repo" clean -fd >> "$TASK_DIR/git-${pr_num}.log" 2>&1

  local before_sha
  before_sha="$(git -C "$TASK_DIR/repo" rev-parse --short HEAD)"

  if [ -n "$merge_base_branch" ]; then
    git -C "$TASK_DIR/repo" fetch origin "$merge_base_branch" >> "$TASK_DIR/git-${pr_num}.log" 2>&1
    git -C "$TASK_DIR/repo" merge --no-edit "origin/${merge_base_branch}" >> "$TASK_DIR/git-${pr_num}.log" 2>&1 || true
  fi

  local t0 t1 elapsed rc after_sha
  t0=$(date +%s)
  (cd "$TASK_DIR/repo" && run_with_timeout 1800 "$DEVIN" --model "$OPUS_MODEL" --permission-mode dangerous --respect-workspace-trust false -p --prompt-file "$prompt_file") > "$TASK_DIR/opus-${pr_num}.log" 2>&1
  rc=$?
  t1=$(date +%s)
  elapsed=$((t1 - t0))

  # Ensure latest local commit is pushed if Opus committed locally
  after_sha="$(git -C "$TASK_DIR/repo" rev-parse --short HEAD)"
  local remote_sha
  git -C "$TASK_DIR/repo" fetch origin "$branch" >> "$TASK_DIR/git-${pr_num}.log" 2>&1 || true
  remote_sha="$(git -C "$TASK_DIR/repo" rev-parse --short "origin/${branch}" 2>/dev/null || echo "unknown")"

  {
    echo "## PR #${pr_num} (${branch})"
    echo "- 模型：\`${OPUS_MODEL}\`"
    echo "- 退出码：${rc}（耗时 ${elapsed}s）"
    echo "- 返修前 SHA：\`${before_sha}\`"
    echo "- 本地 HEAD：\`${after_sha}\` · 远端 HEAD：\`${remote_sha}\`"
    echo "- 最近日志尾部："
    echo '```'
    tail -n 35 "$TASK_DIR/opus-${pr_num}.log" 2>/dev/null || echo "(空)"
    echo '```'
    echo ""
  } >> "$TASK_DIR/summary.md"
}

: > "$TASK_DIR/summary.md"

# Strict sequential execution (only 1 paid Devin Local model at a time): #251 -> #254 -> #252
run_one_pr 251 "feat/1x-n01-lifecycle-db-schema-1221" "$TASK_DIR/prompt-251.md" ""
run_one_pr 254 "feat/1x-n04-kernel-paths-dual-mode-1221" "$TASK_DIR/prompt-254.md" ""
run_one_pr 252 "feat/1x-n03-lifecycle-locks-leases-1221" "$TASK_DIR/prompt-252.md" "feat/1x-n01-lifecycle-db-schema-1221"

{
  echo "# Opus 5.6 串行返修三张核心地基 PR (#251 / #254 / #252) 结果"
  echo ""
  cat "$TASK_DIR/summary.md"
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"

rm -rf "$TASK_DIR/repo"
