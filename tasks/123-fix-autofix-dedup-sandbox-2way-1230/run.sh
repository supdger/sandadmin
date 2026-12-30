#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/auto-fix.sh"
SEEN="$BASE/auto-fix-seen.txt"
CAP_FILE="$BASE/autofix-max-concurrent.txt"
AGY_FLAGS_FILE="$BASE/agy-extra-flags.txt"
AGY="/Applications/Antigravity.app/Contents/Resources/app/bin/agy"
DEVIN="/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin"

mkdir -p "$BASE"

# 1. Detect agy non-sandbox/auto-approve flag
AGY_HELP="$("$AGY" --help 2>&1 || true)"
AGY_EXTRA=""
if printf '%s\n' "$AGY_HELP" | grep -q -- '--yolo'; then
  AGY_EXTRA="--yolo"
elif printf '%s\n' "$AGY_HELP" | grep -q -- '--dangerously-skip-permissions'; then
  AGY_EXTRA="--dangerously-skip-permissions"
elif printf '%s\n' "$AGY_HELP" | grep -q -- '--permission-mode'; then
  AGY_EXTRA="--permission-mode dangerous"
fi
echo "$AGY_EXTRA" > "$AGY_FLAGS_FILE"
echo "Detected agy extra flags: '${AGY_EXTRA:-<none>}'"

# 2. Ensure temporary 2-way cap (reverts to 1 automatically when open 1.x PRs == 0)
echo "2" > "$CAP_FILE"

# 3. Cleanly rewrite auto-fix.sh
cat > "$SCRIPT" <<'FIXEOF'
#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
LOCK="$BASE/auto-fix.lock"
LOG="$BASE/auto-fix.log"
SEEN="$BASE/auto-fix-seen.txt"
AUDIT_SEEN="$BASE/auto-merge-seen.txt"
CLOUD_DIR="$HOME/Desktop/cloud-tasks"
WORK_ROOT="$BASE/auto-fix-work"
CAP_FILE="$BASE/autofix-max-concurrent.txt"
AGY_FLAGS_FILE="$BASE/agy-extra-flags.txt"
SONNET_FILE="$BASE/local-sonnet56-model.txt"
AGY_FB_FILE="$BASE/agy-fallback-model.txt"
AGY="/Applications/Antigravity.app/Contents/Resources/app/bin/agy"
DEVIN="/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin"
REPO="supdger/sandadmin"

mkdir -p "$BASE" "$WORK_ROOT"
touch "$LOG" "$SEEN" "$AUDIT_SEEN"

log() {
  printf '[%s] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*" >> "$LOG"
}

if ! mkdir "$LOCK" 2>/dev/null; then
  # Clear stale lock older than 90 minutes
  if [ -d "$LOCK" ] && [ -n "$(find "$LOCK" -maxdepth 0 -mmin +90 2>/dev/null)" ]; then
    rm -rf "$LOCK"
    mkdir "$LOCK" 2>/dev/null || exit 0
  else
    log "previous auto-fix run still active, skip"
    exit 0
  fi
fi
trap 'rm -rf "$LOCK"' EXIT

log "=== auto-fix patrol start ==="

MAIN_SHA=$(gh api "repos/${REPO}/git/ref/heads/main" --jq '.object.sha' 2>/dev/null || echo "")
if [ -z "$MAIN_SHA" ]; then
  log "failed to fetch main sha, skip"
  exit 0
fi
MAIN_SHORT="${MAIN_SHA:0:12}"

PR_JSON=$(gh pr list -R "$REPO" --state open --limit 50 --json number,title,headRefName,headRefOid,baseRefName,mergeable,statusCheckRollup 2>/dev/null || echo "[]")

# Auto-revert cap to 1 once 1.x backlog (PR >= 250, != 262) is cleared
OPEN_1X_COUNT=$(python3 - "$PR_JSON" <<'PYC'
import json, sys
prs = json.loads(sys.argv[1] or "[]")
print(sum(1 for p in prs if p["number"] >= 250 and p["number"] != 262 and p.get("baseRefName") == "main"))
PYC
)
if [ "${OPEN_1X_COUNT:-0}" -eq 0 ]; then
  echo "1" > "$CAP_FILE"
  log "1.x backlog cleared; auto-reverted concurrency cap to 1"
  exit 0
fi

MAX_CONCURRENT=$(cat "$CAP_FILE" 2>/dev/null || echo "1")
case "$MAX_CONCURRENT" in
  1|2) ;;
  *) MAX_CONCURRENT=2 ;;
esac

CANDIDATES=$(python3 - "$PR_JSON" "$SEEN" "$AUDIT_SEEN" "$CLOUD_DIR" "$MAIN_SHORT" "$MAX_CONCURRENT" <<'PYEOF'
import json, os, sys

prs = json.loads(sys.argv[1] or "[]")
fix_seen_path, audit_seen_path, cloud_dir, main_short, max_conc = sys.argv[2], sys.argv[3], sys.argv[4], sys.argv[5], int(sys.argv[6])

def read_set(p):
    if not os.path.isfile(p):
        return set()
    with open(p, "r", encoding="utf-8", errors="ignore") as f:
        return set(line.strip() for line in f if line.strip())

fix_seen = read_set(fix_seen_path)
audit_seen = read_set(audit_seen_path)

priority = {
    258: 1, 251: 2, 278: 3, 255: 4, 259: 5, 260: 6,
    261: 7, 264: 8, 252: 9, 253: 10, 276: 11
}
group_a_nums = {251, 252, 253, 255, 258, 259, 260, 264}

picked = []
for pr in sorted(prs, key=lambda x: (priority.get(x["number"], 100), x["number"])):
    num = pr["number"]
    if num < 250 or num == 262:
        continue
    if pr.get("baseRefName") != "main":
        continue
    head_sha = pr.get("headRefOid", "")
    head_short = head_sha[:12]
    branch = pr.get("headRefName", "")
    mergeable = pr.get("mergeable", "")
    checks = pr.get("statusCheckRollup") or []

    has_pending = False
    failed_names = []
    for c in checks:
        st = (c.get("status") or "").upper()
        con = (c.get("conclusion") or "").upper()
        name = c.get("name") or c.get("context") or "check"
        if name == "Devin Review":
            continue
        if st in ("IN_PROGRESS", "QUEUED", "PENDING", "WAITING") or (st != "COMPLETED" and not con):
            has_pending = True
        if con in ("FAILURE", "ERROR", "TIMED_OUT", "CANCELLED"):
            failed_names.append(name)

    if has_pending:
        continue

    reasons = []
    if mergeable == "CONFLICTING":
        reasons.append("merge_conflict")
    if failed_names:
        reasons.append("ci_failed:" + ",".join(failed_names))
    task_file = os.path.join(cloud_dir, f"pr-{num}.md")
    if (f"{num}:{head_sha}" in audit_seen or f"{num}:{head_short}" in audit_seen) and os.path.isfile(task_file):
        reasons.append("audit_rejected")

    if not reasons:
        continue

    dedup_key = f"{num}:{head_short}:{main_short}"
    if dedup_key in fix_seen:
        continue

    picked.append((num, branch, head_short, "|".join(reasons), dedup_key))

# Unrelated-module pairing up to max_conc (max 2 during temp 1.x clearance)
group_a = [r for r in picked if r[0] in group_a_nums]
group_b = [r for r in picked if r[0] not in group_a_nums]
selected = []
while len(selected) < max_conc and (group_a or group_b):
    if group_a and len(selected) < max_conc:
        selected.append(group_a.pop(0))
    if group_b and len(selected) < max_conc:
        selected.append(group_b.pop(0))

for row in selected:
    print("\t".join(str(x) for x in row))
PYEOF
)

if [ -z "$CANDIDATES" ]; then
  log "no actionable PRs this round (main=${MAIN_SHORT}, open_1x=${OPEN_1X_COUNT})"
  exit 0
fi

try_commit_and_push() {
  local WORK="$1"
  local NUM="$2"
  local BRANCH="$3"
  local HEAD_SHORT="$4"

  if [ -f "$WORK/.git/MERGE_HEAD" ] || [ -n "$(git -C "$WORK" status --porcelain)" ]; then
    if git -C "$WORK" diff --check >/dev/null 2>&1; then
      git -C "$WORK" add -A
      git -C "$WORK" -c user.name="supdger" -c user.email="supdger@163.com" commit -s -m "fix: auto-sync main and resolve blockers for PR #${NUM}" >/dev/null 2>&1 || true
    else
      log "conflict markers left on #${NUM}, skip push"
      return 1
    fi
  fi

  local NEW_SHA
  NEW_SHA=$(git -C "$WORK" rev-parse HEAD)
  if [ "${NEW_SHA:0:12}" != "$HEAD_SHORT" ]; then
    if git -C "$WORK" push origin "HEAD:${BRANCH}" >/dev/null 2>&1; then
      log "PUSHED #${NUM} (${NEW_SHA:0:12})"
      return 0
    else
      log "push failed for #${NUM}"
      return 1
    fi
  fi
  return 1
}

run_local_sonnet() {
  local WORK="$1"
  local NUM="$2"
  local PROMPT="$3"
  local SONNET_MODEL
  SONNET_MODEL=$(cat "$SONNET_FILE" 2>/dev/null || echo "")
  if [ -z "$SONNET_MODEL" ] || [ ! -x "$DEVIN" ]; then
    log "Devin Local Sonnet 5.6 unavailable for #${NUM}"
    return 1
  fi
  log "Running Devin Local ${SONNET_MODEL} on #${NUM}"
  (cd "$WORK" && "$DEVIN" \
    --model "$SONNET_MODEL" \
    --permission-mode dangerous \
    --respect-workspace-trust false \
    -p --prompt-file "$PROMPT") > "$WORK_ROOT/sonnet56-${NUM}.log" 2>&1
  return $?
}

fix_one() {
  local NUM="$1"
  local BRANCH="$2"
  local HEAD_SHORT="$3"
  local REASONS="$4"
  local DEDUP_KEY="$5"

  log "fixing #${NUM} (${HEAD_SHORT}) reasons=${REASONS}"

  local WORK="$WORK_ROOT/repo-${NUM}"
  rm -rf "$WORK"
  if ! gh repo clone "$REPO" "$WORK" -- --depth=80 >/dev/null 2>&1; then
    log "clone failed for #${NUM}"
    return 1
  fi
  git -C "$WORK" fetch origin main "$BRANCH" >/dev/null 2>&1 || true
  git -C "$WORK" checkout -B "$BRANCH" "origin/$BRANCH" >/dev/null 2>&1 || true

  local DESK_NOTE=""
  if [ -f "$CLOUD_DIR/pr-${NUM}.md" ]; then
    DESK_NOTE=$(cat "$CLOUD_DIR/pr-${NUM}.md")
  fi

  local PROMPT="$WORK_ROOT/prompt-${NUM}.md"
  cat > "$PROMPT" <<PEOF
你在当前目录自动返修 supdger/sandadmin 的 PR #${NUM}（分支 ${BRANCH}）。
触发原因：${REASONS}

请严格按以下步骤在前台执行（禁止把测试或命令放到后台跑）：
1. 执行 \`git merge origin/main\`，解决所有合并冲突并同时保留最新 origin/main 与本 PR #${NUM} 的全部核心功能。
2. 如存在失败 CI（${REASONS}），用 \`gh pr checks ${NUM} -R ${REPO}\` 或 \`gh run view --log-failed\` 定位真实报错并彻底修复，补齐回归测试。
3. 如存在最新审回单，逐条闭合其中所有 P1 问题：
${DESK_NOTE}
4. 铁律：严禁修改 0015-0040 历史迁移；新增/改动报错文案必须通过 ErrorI18nGateTest；严禁新建 PR，严禁 force-push。
5. 前台运行 \`bash tools/pre-merge.sh --fast\` 与 \`(cd server && composer audit --locked)\`，确保全部通过。
6. 确认 \`git status\` 干净，用 \`git commit -s\` 完成提交（不要 push，外层脚本统一 push）。
PEOF

  local PUSHED=0
  local AGY_EXTRA
  AGY_EXTRA=$(cat "$AGY_FLAGS_FILE" 2>/dev/null || echo "")

  if echo "$REASONS" | grep -qi "rejected"; then
    run_local_sonnet "$WORK" "$NUM" "$PROMPT" || true
    if try_commit_and_push "$WORK" "$NUM" "$BRANCH" "$HEAD_SHORT"; then
      PUSHED=1
    fi
  else
    # Try Antigravity Gemini 4 Neon first
    # shellcheck disable=SC2086
    (cd "$WORK" && "$AGY" $AGY_EXTRA \
      --print="$(cat "$PROMPT")" \
      --model gemini-4-neon-medium \
      --print-timeout 1800s) > "$WORK_ROOT/neon-${NUM}.log" 2>&1 || true

    if try_commit_and_push "$WORK" "$NUM" "$BRANCH" "$HEAD_SHORT"; then
      PUSHED=1
    else
      # Fallback 1: Antigravity Claude if quota/429 and no sandbox block
      local AGY_FB
      AGY_FB=$(cat "$AGY_FB_FILE" 2>/dev/null || echo "")
      if [ -n "$AGY_FB" ] && grep -qiE "429|RESOURCE_EXHAUSTED|quota|rate.?limit" "$WORK_ROOT/neon-${NUM}.log" 2>/dev/null; then
        log "Neon quota hit on #${NUM}, trying Antigravity ${AGY_FB}"
        # shellcheck disable=SC2086
        (cd "$WORK" && "$AGY" $AGY_EXTRA \
          --print="$(cat "$PROMPT")" \
          --model "$AGY_FB" \
          --print-timeout 1800s) > "$WORK_ROOT/claude-${NUM}.log" 2>&1 || true
        if try_commit_and_push "$WORK" "$NUM" "$BRANCH" "$HEAD_SHORT"; then
          PUSHED=1
        fi
      fi

      # Fallback 2: If agy hit sandbox block or produced no commit, escalate to Devin Local Sonnet 5.6
      if [ "$PUSHED" -eq 0 ]; then
        log "Antigravity produced no push for #${NUM}, escalating to Devin Local Sonnet 5.6"
        run_local_sonnet "$WORK" "$NUM" "$PROMPT" || true
        if try_commit_and_push "$WORK" "$NUM" "$BRANCH" "$HEAD_SHORT"; then
          PUSHED=1
        fi
      fi
    fi
  fi

  if [ "$PUSHED" -eq 1 ]; then
    echo "$DEDUP_KEY" >> "$SEEN"
  else
    log "no push landed for #${NUM}, NOT marking dedup so next round retries"
  fi
  rm -rf "$WORK"
}

while IFS=$'\t' read -r NUM BRANCH HEAD_SHORT REASONS DEDUP_KEY; do
  [ -z "$NUM" ] && continue
  fix_one "$NUM" "$BRANCH" "$HEAD_SHORT" "$REASONS" "$DEDUP_KEY" &
done <<< "$CANDIDATES"
wait

log "=== auto-fix patrol finished ==="
FIXEOF

chmod +x "$SCRIPT"
bash -n "$SCRIPT"
echo "auto-fix.sh syntax OK"

# 4. Clear stale false-dedup records and immediately kick a patrol in background
: > "$SEEN"
rm -rf "$BASE/auto-fix.lock"
echo "Cleared stale auto-fix-seen.txt"

nohup bash "$SCRIPT" >/dev/null 2>&1 &
sleep 3
bash "$BASE/live-monitor.sh" >/dev/null 2>&1 || true
echo "Kicked auto-fix.sh immediately and refreshed live-monitor.sh"
