#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/auto-fix.sh"
PLIST="$HOME/Library/LaunchAgents/com.assistant.autofix.plist"
TASK_DIR="$(pwd)"
mkdir -p "$BASE" "$HOME/Library/LaunchAgents"

cat > "$SCRIPT" <<'FIXEOF'
#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
LOCKDIR="$BASE/.auto-fix.lock"
SEEN="$BASE/auto-fix-seen.txt"
AUDIT_SEEN="$BASE/auto-audit-seen.txt"
LOG="$BASE/auto-fix.log"
CLOUD_DIR="$HOME/Desktop/cloud-tasks"
REPO="supdger/sandadmin"
AGY="$HOME/.local/bin/agy"
WORK_ROOT="$BASE/auto-fix-work"

mkdir -p "$BASE" "$WORK_ROOT"
touch "$SEEN" "$AUDIT_SEEN" "$LOG"

log() {
  echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*" >> "$LOG"
}

if ! mkdir "$LOCKDIR" 2>/dev/null; then
  exit 0
fi
trap 'rmdir "$LOCKDIR" 2>/dev/null || true' EXIT

if [ -f "$BASE/q/PAUSE" ]; then
  exit 0
fi

log "=== auto-fix patrol started ==="

MAIN_SHA=$(gh api "repos/${REPO}/git/ref/heads/main" --jq '.object.sha' 2>/dev/null || echo "")
if [ -z "$MAIN_SHA" ]; then
  log "failed to fetch main sha"
  exit 0
fi
MAIN_SHORT="${MAIN_SHA:0:12}"

PRS_JSON=$(gh pr list -R "$REPO" --state open --limit 50 --json number,baseRefName,headRefName,headRefOid,mergeable,statusCheckRollup 2>/dev/null || echo "[]")

CANDIDATES=$(PRS_JSON="$PRS_JSON" AUDIT_SEEN="$AUDIT_SEEN" SEEN="$SEEN" MAIN_SHORT="$MAIN_SHORT" CLOUD_DIR="$CLOUD_DIR" python3 - <<'PYEOF'
import json, os

prs = json.loads(os.environ.get("PRS_JSON", "[]"))
main_short = os.environ.get("MAIN_SHORT", "")
cloud_dir = os.environ.get("CLOUD_DIR", "")

def load_set(path):
    try:
        with open(path) as f:
            return set(line.strip() for line in f if line.strip())
    except Exception:
        return set()

audit_seen = load_set(os.environ.get("AUDIT_SEEN", ""))
fix_seen = load_set(os.environ.get("SEEN", ""))

priority = {251: 0, 280: 1, 258: 2, 269: 3, 278: 4, 259: 5, 261: 6, 255: 7, 260: 8, 264: 9, 276: 10}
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

    # Skip if CI is currently running/pending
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
    # Check if already audited & rejected by Sol/Neon on this exact head_sha
    task_file = os.path.join(cloud_dir, f"pr-{num}.md")
    if (f"{num}:{head_sha}" in audit_seen or f"{num}:{head_short}" in audit_seen) and os.path.isfile(task_file):
        reasons.append("audit_rejected")

    if not reasons:
        continue

    dedup_key = f"{num}:{head_short}:{main_short}"
    if dedup_key in fix_seen:
        continue

    picked.append((num, branch, head_short, "|".join(reasons), dedup_key))
    if len(picked) >= 2:
        break

for row in picked:
    print("\t".join(str(x) for x in row))
PYEOF
)

if [ -z "$CANDIDATES" ]; then
  log "no actionable PRs this round (main=${MAIN_SHORT})"
  exit 0
fi

fix_one() {
  local NUM="$1"
  local BRANCH="$2"
  local HEAD_SHORT="$3"
  local REASONS="$4"
  local DEDUP_KEY="$5"

  echo "$DEDUP_KEY" >> "$SEEN"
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

  (cd "$WORK" && "$AGY" \
    --print="$(cat "$PROMPT")" \
    --model gemini-4-neon-medium \
    --print-timeout 1800s) > "$WORK_ROOT/neon-${NUM}.log" 2>&1
  local EC=$?
  if [ "$EC" -eq 0 ]; then
    if [ -f "$WORK/.git/MERGE_HEAD" ] || [ -n "$(git -C "$WORK" status --porcelain)" ]; then
      if git -C "$WORK" diff --check >/dev/null 2>&1; then
        git -C "$WORK" add -A
        git -C "$WORK" -c user.name="supdger" -c user.email="supdger@163.com" commit -s -m "fix: auto-sync main and resolve blockers for PR #${NUM}" >/dev/null 2>&1 || true
      else
        log "conflict markers left on #${NUM}, skip push"
        rm -rf "$WORK"
        return 1
      fi
    fi
    local NEW_SHA
    NEW_SHA=$(git -C "$WORK" rev-parse HEAD)
    if [ "${NEW_SHA:0:12}" != "$HEAD_SHORT" ]; then
      if git -C "$WORK" push origin "HEAD:${BRANCH}" >/dev/null 2>&1; then
        log "PUSHED #${NUM} (${NEW_SHA:0:12})"
      else
        log "push failed for #${NUM}"
      fi
    else
      log "no new commit produced for #${NUM}"
    fi
  else
    log "neon failed for #${NUM} (ec=${EC})"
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
SYNTAX_EC=$?

cat > "$PLIST" <<PLISTEOF
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>Label</key>
  <string>com.assistant.autofix</string>
  <key>ProgramArguments</key>
  <array>
    <string>/bin/bash</string>
    <string>${SCRIPT}</string>
  </array>
  <key>StartInterval</key>
  <integer>900</integer>
  <key>RunAtLoad</key>
  <true/>
  <key>StandardOutPath</key>
  <string>${BASE}/auto-fix-launchd.out.log</string>
  <key>StandardErrorPath</key>
  <string>${BASE}/auto-fix-launchd.err.log</string>
</dict>
</plist>
PLISTEOF

launchctl bootout "gui/$(id -u)" "$PLIST" 2>/dev/null || true
launchctl bootstrap "gui/$(id -u)" "$PLIST" 2>/dev/null || launchctl load -w "$PLIST" 2>/dev/null || true
sleep 5

{
  echo "# 第 112 批：安装本机全自动返修闭环（auto-fix.sh）结果"
  echo ""
  echo "- bash -n 语法检查：ec=${SYNTAX_EC}"
  echo "- launchctl 状态：$(launchctl list | grep com.assistant.autofix || echo not_found)"
  echo ""
  echo "## auto-fix.log 尾"
  tail -n 20 "$BASE/auto-fix.log" 2>/dev/null || true
} > "$TASK_DIR/RESULT.md"
