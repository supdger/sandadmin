#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
AGY_SCRIPT="$BASE/agy-fix.sh"
SONNET_SCRIPT="$BASE/auto-fix.sh"
AGY_PLIST="$HOME/Library/LaunchAgents/com.assistant.agyfix.plist"
AGY_TRIED="$BASE/agy-tried.txt"

mkdir -p "$BASE" "$BASE/auto-fix-work" "$HOME/Library/LaunchAgents"
touch "$AGY_TRIED"

# Seed agy-tried.txt from existing neon-*.log / claude-*.log so PRs already tried by agy go straight to Sonnet 5.6
for lf in "$BASE"/auto-fix-work/neon-*.log "$BASE"/auto-fix-work/claude-*.log; do
  [ -f "$lf" ] || continue
  bn=$(basename "$lf")
  prn=$(echo "$bn" | sed -E 's/^(neon|claude)-([0-9]+)\.log$/\2/')
  if [[ "$prn" =~ ^[0-9]+$ ]]; then
    grep -qx "$prn" "$AGY_TRIED" 2>/dev/null || echo "$prn" >> "$AGY_TRIED"
  fi
done
echo "Seeded agy-tried.txt: $(tr '\n' ' ' < "$AGY_TRIED")"

# 1. Write independent Antigravity pipeline (agy-fix.sh)
cat > "$AGY_SCRIPT" <<'AGYEOF'
#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
LOCK="$BASE/agy-fix.lock"
LOG="$BASE/agy-fix.log"
AUDIT_SEEN="$BASE/auto-audit-seen.txt"
AGY_TRIED="$BASE/agy-tried.txt"
AGY_FLAGS_FILE="$BASE/agy-extra-flags.txt"
AGY_FB_FILE="$BASE/agy-fallback-model.txt"
CLOUD_DIR="$HOME/Desktop/cloud-tasks"
WORK_ROOT="$BASE/auto-fix-work"
AGY="/Applications/Antigravity.app/Contents/Resources/app/bin/agy"
REPO="supdger/sandadmin"

mkdir -p "$BASE" "$WORK_ROOT"
touch "$LOG" "$AUDIT_SEEN" "$AGY_TRIED"

log() {
  printf '[%s] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*" >> "$LOG"
}

if ! mkdir "$LOCK" 2>/dev/null; then
  if [ -d "$LOCK" ] && [ -n "$(find "$LOCK" -maxdepth 0 -mmin +60 2>/dev/null)" ]; then
    rm -rf "$LOCK"
    mkdir "$LOCK" 2>/dev/null || exit 0
  else
    log "agy-fix already running, skip"
    exit 0
  fi
fi
trap 'rm -rf "$LOCK"' EXIT

log "=== agy-fix patrol start ==="
PR_JSON=$(gh pr list -R "$REPO" --state open --limit 50 --json number,headRefName,headRefOid,baseRefName,mergeable,statusCheckRollup 2>/dev/null || echo "[]")

CANDIDATES=$(python3 - "$PR_JSON" "$AUDIT_SEEN" "$AGY_TRIED" "$CLOUD_DIR" <<'PYEOF'
import json, os, sys

prs = json.loads(sys.argv[1] or "[]")
audit_seen_path, agy_tried_path, cloud_dir = sys.argv[2], sys.argv[3], sys.argv[4]

def read_set(p):
    if not os.path.isfile(p):
        return set()
    with open(p, "r", encoding="utf-8", errors="ignore") as f:
        return set(line.strip() for line in f if line.strip())

audit_seen = read_set(audit_seen_path)
agy_tried = read_set(agy_tried_path)

picked = []
for pr in sorted(prs, key=lambda x: x["number"]):
    num = pr["number"]
    if num < 250 or num in (262, 264):
        continue
    if pr.get("baseRefName") != "main":
        continue
    if str(num) in agy_tried:
        continue
    head_sha = pr.get("headRefOid", "")
    head_short = head_sha[:12]
    branch = pr.get("headRefName", "")
    mergeable = pr.get("mergeable", "")
    checks = pr.get("statusCheckRollup") or []

    # Skip Sol-rejected PRs (they belong exclusively to Sonnet 5.6)
    task_file = os.path.join(cloud_dir, f"pr-{num}.md")
    if (f"{num}:{head_sha}" in audit_seen or f"{num}:{head_short}" in audit_seen) and os.path.isfile(task_file):
        continue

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
    if not reasons:
        continue

    picked.append((num, branch, head_short, "|".join(reasons)))
    if len(picked) >= 2:
        break

for row in picked:
    print("\t".join(str(x) for x in row))
PYEOF
)

if [ -z "$CANDIDATES" ]; then
  log "no untried agy PRs this round"
  exit 0
fi

run_agy_one() {
  local NUM="$1"
  local BRANCH="$2"
  local HEAD_SHORT="$3"
  local REASONS="$4"

  log "agy fixing #${NUM} (${HEAD_SHORT}) reasons=${REASONS}"
  local WORK="$WORK_ROOT/agy-repo-${NUM}"
  rm -rf "$WORK"
  if ! gh repo clone "$REPO" "$WORK" -- --depth=80 >/dev/null 2>&1; then
    log "clone failed for #${NUM}"
    return 1
  fi
  git -C "$WORK" fetch origin main "$BRANCH" >/dev/null 2>&1 || true
  git -C "$WORK" checkout -B "$BRANCH" "origin/$BRANCH" >/dev/null 2>&1 || true

  local PROMPT="$WORK_ROOT/agy-prompt-${NUM}.md"
  cat > "$PROMPT" <<PEOF
你在当前目录修复 supdger/sandadmin PR #${NUM}（分支 ${BRANCH}）。
触发原因：${REASONS}
步骤（前台执行）：
1. 执行 git merge origin/main 解决所有合并冲突并保留两端核心功能。
2. 修复失败 CI（${REASONS}），严禁改 0015-0040 历史迁移，报错文案需过 ErrorI18nGateTest，严禁新建 PR 或 force-push。
3. 运行 bash tools/pre-merge.sh --fast，用 git commit -s 提交（不要 push，外层统一 push）。
PEOF

  local AGY_EXTRA
  AGY_EXTRA=$(cat "$AGY_FLAGS_FILE" 2>/dev/null || echo "")
  # shellcheck disable=SC2086
  (cd "$WORK" && "$AGY" $AGY_EXTRA \
    --print="$(cat "$PROMPT")" \
    --model gemini-4-neon-medium \
    --print-timeout 1500s) > "$WORK_ROOT/neon-${NUM}.log" 2>&1 || true

  local PUSHED=0
  if [ -f "$WORK/.git/MERGE_HEAD" ] || [ -n "$(git -C "$WORK" status --porcelain)" ]; then
    if git -C "$WORK" diff --check >/dev/null 2>&1; then
      git -C "$WORK" add -A
      git -C "$WORK" -c user.name="supdger" -c user.email="supdger@163.com" commit -s -m "fix: agy sync main and resolve blockers for PR #${NUM}" >/dev/null 2>&1 || true
    fi
  fi
  local NEW_SHA
  NEW_SHA=$(git -C "$WORK" rev-parse HEAD)
  if [ "${NEW_SHA:0:12}" != "$HEAD_SHORT" ] && git -C "$WORK" push origin "HEAD:${BRANCH}" >/dev/null 2>&1; then
    PUSHED=1
    log "AGY PUSHED #${NUM} (${NEW_SHA:0:12})"
  else
    local AGY_FB
    AGY_FB=$(cat "$AGY_FB_FILE" 2>/dev/null || echo "")
    if [ -n "$AGY_FB" ] && grep -qiE "429|RESOURCE_EXHAUSTED|quota|rate.?limit" "$WORK_ROOT/neon-${NUM}.log" 2>/dev/null; then
      # shellcheck disable=SC2086
      (cd "$WORK" && "$AGY" $AGY_EXTRA \
        --print="$(cat "$PROMPT")" \
        --model "$AGY_FB" \
        --print-timeout 1500s) > "$WORK_ROOT/claude-${NUM}.log" 2>&1 || true
      if [ -f "$WORK/.git/MERGE_HEAD" ] || [ -n "$(git -C "$WORK" status --porcelain)" ]; then
        if git -C "$WORK" diff --check >/dev/null 2>&1; then
          git -C "$WORK" add -A
          git -C "$WORK" -c user.name="supdger" -c user.email="supdger@163.com" commit -s -m "fix: agy fallback resolve blockers for PR #${NUM}" >/dev/null 2>&1 || true
        fi
      fi
      NEW_SHA=$(git -C "$WORK" rev-parse HEAD)
      if [ "${NEW_SHA:0:12}" != "$HEAD_SHORT" ] && git -C "$WORK" push origin "HEAD:${BRANCH}" >/dev/null 2>&1; then
        PUSHED=1
        log "AGY FALLBACK PUSHED #${NUM} (${NEW_SHA:0:12})"
      fi
    fi
  fi

  # Always mark tried by agy so if it didn't push (or CI still fails after push), Sonnet 5.6 takes over automatically
  grep -qx "$NUM" "$AGY_TRIED" 2>/dev/null || echo "$NUM" >> "$AGY_TRIED"
  if [ "$PUSHED" -eq 0 ]; then
    log "agy did not push #${NUM}; handed off to Sonnet 5.6 pipeline"
  fi
  rm -rf "$WORK"
}

while IFS=$'\t' read -r NUM BRANCH HEAD_SHORT REASONS; do
  [ -z "$NUM" ] && continue
  run_agy_one "$NUM" "$BRANCH" "$HEAD_SHORT" "$REASONS" &
done <<< "$CANDIDATES"
wait

log "=== agy-fix patrol finished ==="
AGYEOF

chmod +x "$AGY_SCRIPT"
bash -n "$AGY_SCRIPT"
echo "agy-fix.sh syntax OK"

# 2. Update auto-fix.sh to be the dedicated Sonnet 5.6 pipeline (handles Sol-rejected + agy-tried + #264, max 2 temp -> auto-revert 1)
python3 - "$SONNET_SCRIPT" <<'PYEOF'
import sys

p = sys.argv[1]
with open(p, "r", encoding="utf-8") as f:
    s = f.read()

old_cand = 'CANDIDATES=$(python3 - "$PR_JSON" "$SEEN" "$AUDIT_SEEN" "$CLOUD_DIR" "$MAIN_SHORT" "$MAX_CONCURRENT" <<\'PYEOF\''
new_cand = 'AGY_TRIED="$BASE/agy-tried.txt"; touch "$AGY_TRIED"\nCANDIDATES=$(python3 - "$PR_JSON" "$SEEN" "$AUDIT_SEEN" "$CLOUD_DIR" "$MAIN_SHORT" "$MAX_CONCURRENT" "$AGY_TRIED" <<\'PYEOF\''
if old_cand in s:
    s = s.replace(old_cand, new_cand, 1)

old_args = 'fix_seen_path, audit_seen_path, cloud_dir, main_short, max_conc = sys.argv[2], sys.argv[3], sys.argv[4], sys.argv[5], int(sys.argv[6])'
new_args = 'fix_seen_path, audit_seen_path, cloud_dir, main_short, max_conc, agy_tried_path = sys.argv[2], sys.argv[3], sys.argv[4], sys.argv[5], int(sys.argv[6]), sys.argv[7]'
if old_args in s:
    s = s.replace(old_args, new_args, 1)

old_sets = 'audit_seen = read_set(audit_seen_path)'
new_sets = 'audit_seen = read_set(audit_seen_path)\nagy_tried = read_set(agy_tried_path)'
if old_sets in s and 'agy_tried = read_set' not in s:
    s = s.replace(old_sets, new_sets, 1)

old_check = '    if not reasons:\n        continue'
new_check = '''    if not reasons:
        continue
    # Only pick PRs ready for Sonnet 5.6: Sol-rejected, already tried by agy, or #264
    is_sonnet_ready = ("audit_rejected" in reasons) or (str(num) in agy_tried) or (num == 264)
    if not is_sonnet_ready:
        continue'''
if 'is_sonnet_ready' not in s:
    if old_check not in s:
        print("ERROR: old_check not found")
        sys.exit(1)
    s = s.replace(old_check, new_check, 1)

# Route all candidates picked by auto-fix.sh directly to Devin Local Sonnet 5.6
for old_cond in (
    '  if [ "$NUM" = "264" ] || echo "$REASONS" | grep -qi "rejected"; then',
    '  if echo "$REASONS" | grep -qi "rejected"; then',
):
    if old_cond in s:
        s = s.replace(old_cond, '  if true; then', 1)
        break

with open(p, "w", encoding="utf-8") as f:
    f.write(s)
print("Updated auto-fix.sh as dedicated Sonnet 5.6 pipeline")
PYEOF

bash -n "$SONNET_SCRIPT"
echo "auto-fix.sh syntax OK"

# 3. Install LaunchAgent for agy-fix.sh (every 10 minutes)
cat > "$AGY_PLIST" <<PLISTEOF
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>Label</key>
  <string>com.assistant.agyfix</string>
  <key>ProgramArguments</key>
  <array>
    <string>/bin/bash</string>
    <string>${AGY_SCRIPT}</string>
  </array>
  <key>StartInterval</key>
  <integer>600</integer>
  <key>RunAtLoad</key>
  <true/>
  <key>StandardOutPath</key>
  <string>${BASE}/agy-fix-launchd.log</string>
  <key>StandardErrorPath</key>
  <string>${BASE}/agy-fix-launchd.log</string>
</dict>
</plist>
PLISTEOF

launchctl bootout "gui/$(id -u)" "$AGY_PLIST" 2>/dev/null || true
launchctl bootstrap "gui/$(id -u)" "$AGY_PLIST"
nohup bash "$SONNET_SCRIPT" </dev/null >/dev/null 2>&1 &
echo "Loaded com.assistant.agyfix and kicked dedicated Sonnet 5.6 pipeline"
