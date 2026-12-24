#!/bin/bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/auto-audit.sh"
PLIST="$HOME/Library/LaunchAgents/com.assistant.autoaudit.plist"
TASK_DIR="$(pwd)"

mkdir -p "$BASE" "$HOME/Library/LaunchAgents"

cat > "$SCRIPT" <<'AUDIT_EOF'
#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
QDIR="$BASE/q"
LOCKDIR="$BASE/.auto-audit.lock"
SEEN="$BASE/auto-audit-seen.txt"
NEON_FAIL="$BASE/auto-audit-neon-failed.txt"
LOG="$BASE/auto-audit.log"
REPO="supdger/sandadmin"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
AGY="$HOME/.local/bin/agy"

# 尊重队列暂停开关
[ -f "$QDIR/PAUSE" ] && exit 0

# 单实例锁（防止并发重叠）
if ! mkdir "$LOCKDIR" 2>/dev/null; then
  # 清理超过 2 小时的陈旧锁
  if [ -n "$(find "$LOCKDIR" -maxdepth 0 -mmin +120 2>/dev/null)" ]; then
    rm -rf "$LOCKDIR"
    mkdir "$LOCKDIR" 2>/dev/null || exit 0
  else
    exit 0
  fi
fi
trap 'rm -rf "$LOCKDIR"' EXIT

touch "$SEEN" "$NEON_FAIL"

log() {
  echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*" >> "$LOG"
}

# 1. 若 #251 已合入 main，自动将 #252/#253 的 base 切回 main
PR251_STATE=$(gh pr view 251 -R "$REPO" --json state -q '.state' 2>/dev/null || echo "OPEN")
if [ "$PR251_STATE" = "MERGED" ]; then
  for dep in 252 253; do
    DEP_BASE=$(gh pr view "$dep" -R "$REPO" --json state,baseRefName -q 'select(.state=="OPEN") | .baseRefName' 2>/dev/null || echo "")
    if [ -n "$DEP_BASE" ] && [ "$DEP_BASE" != "main" ]; then
      gh pr edit "$dep" -R "$REPO" --base main >> "$LOG" 2>&1 && log "retargeted #${dep} base to main"
    fi
  done
fi

# 2. 扫描 #250-#299 中 base=main、无冲突、全绿、未审过当前 SHA 的 PR（跳过已废弃的 #262）
PRS_JSON=$(gh pr list -R "$REPO" --state open --limit 50 --json number,baseRefName,mergeable,headRefOid,headRefName 2>/dev/null || echo "[]")

NEON_BATCH=()
SOL_BATCH=()

while IFS=$'\t' read -r NUM BASE_REF MERGEABLE SHA HEAD_REF; do
  [ -z "$NUM" ] && continue
  [ "$NUM" -lt 250 ] && continue
  [ "$NUM" -eq 262 ] && continue
  [ "$BASE_REF" != "main" ] && continue
  [ "$MERGEABLE" != "MERGEABLE" ] && continue
  if grep -qx "${NUM}:${SHA}" "$SEEN" 2>/dev/null; then
    continue
  fi
  # 仅处理 CI 全绿的 PR
  if ! gh pr checks "$NUM" -R "$REPO" >/dev/null 2>&1; then
    continue
  fi
  # 外围 PR（269/270/277 或 docs/test/perf 分支）首次走 Neon，Neon 曾打回则升级 Sol
  IS_PERIPHERAL=0
  case "$NUM" in
    269|270|277) IS_PERIPHERAL=1 ;;
  esac
  if [ "$IS_PERIPHERAL" -eq 1 ] && ! grep -qx "$NUM" "$NEON_FAIL" 2>/dev/null; then
    if [ "${#NEON_BATCH[@]}" -lt 3 ]; then
      NEON_BATCH+=("${NUM}:${SHA}")
    fi
  else
    if [ "${#SOL_BATCH[@]}" -lt 3 ]; then
      SOL_BATCH+=("${NUM}:${SHA}")
    fi
  fi
done < <(python3 -c '
import json, sys
data = json.load(sys.stdin)
for pr in sorted(data, key=lambda x: x["number"]):
    print(f"{pr[\"number\"]}\t{pr[\"baseRefName\"]}\t{pr[\"mergeable\"]}\t{pr[\"headRefOid\"]}\t{pr[\"headRefName\"]}")
' <<< "$PRS_JSON")

if [ "${#NEON_BATCH[@]}" -eq 0 ] && [ "${#SOL_BATCH[@]}" -eq 0 ]; then
  exit 0
fi

WORK="$BASE/auto-audit-work"
rm -rf "$WORK"
mkdir -p "$WORK"
MERGED=()
REJECTED=()
SUMMARY_BODY=""

# 3. 先跑 Neon 批次（零 GPT 额度）
if [ "${#NEON_BATCH[@]}" -gt 0 ] && [ -x "$AGY" ]; then
  gh repo clone "$REPO" "$WORK/repo-neon" -- --depth=60 >/dev/null 2>&1
  git -C "$WORK/repo-neon" fetch origin main >/dev/null 2>&1
  for item in "${NEON_BATCH[@]}"; do
    NUM="${item%%:*}"
    SHA="${item##*:}"
    git -C "$WORK/repo-neon" fetch origin "pull/${NUM}/head:pr-${NUM}" >/dev/null 2>&1 || continue
    DIFF_STAT=$(git -C "$WORK/repo-neon" diff --stat "origin/main...pr-${NUM}" 2>/dev/null | tail -n 30)
    PROMPT="只读终审 supdger/sandadmin PR #${NUM}（当前目录 ./repo-neon，分支 pr-${NUM} 对照 origin/main）。不得修改任何文件。请基于真实 git diff 审查是否存在 P0/P1 安全、数据、崩溃或门禁问题。第一行严格输出 VERDICT: APPROVE 或 VERDICT: REJECT，随后简明列出核验结论或精确文件行号 P1。"
    OUT=$(cd "$WORK" && "$AGY" --print="$PROMPT" --model gemini-4-neon-medium --print-timeout 600s 2>&1 || true)
    VERDICT=$(echo "$OUT" | grep -m1 '^VERDICT:' || echo "VERDICT: REJECT")
    echo "${NUM}:${SHA}" >> "$SEEN"
    if echo "$VERDICT" | grep -q 'VERDICT: APPROVE'; then
      if gh pr checks "$NUM" -R "$REPO" >/dev/null 2>&1 && gh pr merge "$NUM" -R "$REPO" --squash --delete-branch=false >> "$LOG" 2>&1; then
        MERGED+=("#${NUM}(Neon)")
        log "MERGED #${NUM} via Neon (${SHA})"
      else
        REJECTED+=("#${NUM}(Neon_merge_failed)")
      fi
    else
      echo "$NUM" >> "$NEON_FAIL"
      REJECTED+=("#${NUM}(Neon_reject->escalate_Sol)")
      log "REJECTED #${NUM} via Neon (${SHA})"
    fi
    SUMMARY_BODY+=$'\n'"### PR #${NUM} (Neon · ${SHA:0:7})"$'\n'"${VERDICT}"$'\n'
  done
  rm -rf "$WORK/repo-neon"
fi

# 4. 再跑 Sol 批次（每批最多 3 张核心 PR，只读审查 + 自动合入）
if [ "${#SOL_BATCH[@]}" -gt 0 ] && [ -x "$CODEX" ]; then
  gh repo clone "$REPO" "$WORK/repo" -- --depth=80 >/dev/null 2>&1
  git -C "$WORK/repo" fetch origin main >/dev/null 2>&1
  NUMS_LIST=""
  for item in "${SOL_BATCH[@]}"; do
    NUM="${item%%:*}"
    NUMS_LIST+=" ${NUM}"
    git -C "$WORK/repo" fetch origin "pull/${NUM}/head:pr-${NUM}" >/dev/null 2>&1 || true
  done
  NUMS_LIST="${NUMS_LIST# }"

  cat > "$WORK/sol-prompt.md" <<SOL_PROMPT
你现在对 supdger/sandadmin 的以下全绿 PR 做只读最终安全与工程审查，并给出可无冲突合入 origin/main 的精确顺序：${NUMS_LIST}。
本地仓库在 ./repo，包含 origin/main 及对应 pr-<编号> 分支。
严格规则：
1. 只读审查，绝不修改 ./repo 内任何文件。
2. 必须基于实际 git diff 与源码核验最新提交，不得只看描述；核对无 P0/P1 安全、并发、权限、双库或合并冲突阻断。
3. 第一行严格输出：
   MERGE_ORDER: <可合入的编号空格分隔，按合入顺序；若均未通过输出 MERGE_ORDER: NONE>
4. 随后分 PR 简明写核验结论；若有未通过项写明精确文件、行号与最低验收标准。
SOL_PROMPT

  (cd "$WORK" && "$CODEX" exec \
    --skip-git-repo-check \
    --model gpt-6.2-sol \
    -c model_reasoning_effort=high \
    --sandbox read-only \
    -o "$WORK/sol-report.md" \
    - < "$WORK/sol-prompt.md") > "$WORK/sol-stdout.log" 2>&1
  SOL_EC=$?

  for item in "${SOL_BATCH[@]}"; do
    echo "$item" >> "$SEEN"
  done

  ORDER_LINE=$(grep -m1 '^MERGE_ORDER:' "$WORK/sol-report.md" 2>/dev/null || echo "MERGE_ORDER: NONE")
  ORDER_VAL=$(echo "$ORDER_LINE" | sed 's/^MERGE_ORDER:[[:space:]]*//')
  if [ "$SOL_EC" -eq 0 ] && [ "$ORDER_VAL" != "NONE" ] && [ -n "$ORDER_VAL" ]; then
    for num in $ORDER_VAL; do
      if ! [[ "$num" =~ ^[0-9]+$ ]]; then continue; fi
      if gh pr checks "$num" -R "$REPO" >/dev/null 2>&1 && gh pr merge "$num" -R "$REPO" --squash --delete-branch=false >> "$LOG" 2>&1; then
        MERGED+=("#${num}(Sol)")
        log "MERGED #${num} via Sol"
      else
        REJECTED+=("#${num}(Sol_merge_failed)")
      fi
    done
  fi
  for item in "${SOL_BATCH[@]}"; do
    NUM="${item%%:*}"
    if ! echo " $ORDER_VAL " | grep -q " ${NUM} "; then
      REJECTED+=("#${NUM}(Sol_reject)")
      log "REJECTED #${NUM} via Sol"
    fi
  done

  SUMMARY_BODY+=$'\n'"## Sol 批次 (${NUMS_LIST})"$'\n'"- 审定顺序：${ORDER_LINE}"$'\n'
  SUMMARY_BODY+=$'\n'"$(head -n 60 "$WORK/sol-report.md" 2>/dev/null || tail -n 30 "$WORK/sol-stdout.log")"$'\n'
  rm -rf "$WORK/repo"
fi

# 5. 将最新巡检结果同步推回 assistant-queue/results/auto-audit-latest/RESULT.md（零 Bot ACU）
if [ -d "$QDIR/.git" ]; then
  mkdir -p "$QDIR/results/auto-audit-latest"
  {
    echo "# 本机自动巡检审合最新快照"
    echo ""
    echo "- 更新时间：$(date '+%Y-%m-%d %H:%M:%S %Z')"
    echo "- 本轮合入主干：${MERGED[*]:-无}"
    echo "- 本轮退回/未合：${REJECTED[*]:-无}"
    echo "$SUMMARY_BODY"
    echo "=== RUN COMPLETE ==="
  } > "$QDIR/results/auto-audit-latest/RESULT.md"
  (cd "$QDIR" && git pull --rebase --autostash origin assistant-queue >/dev/null 2>&1 || true
   git add results/auto-audit-latest/RESULT.md >/dev/null 2>&1
   git -c user.name="supdger" -c user.email="supdger@163.com" commit -m "auto-audit: $(date '+%m%d-%H%M') merged=${MERGED[*]:-none}" >/dev/null 2>&1 || true
   git push origin HEAD:assistant-queue >/dev/null 2>&1 || true)
fi

rm -rf "$WORK"
AUDIT_EOF

chmod +x "$SCRIPT"

cat > "$PLIST" <<PLIST_EOF
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>Label</key>
  <string>com.assistant.autoaudit</string>
  <key>ProgramArguments</key>
  <array>
    <string>/bin/bash</string>
    <string>${SCRIPT}</string>
  </array>
  <key>StartInterval</key>
  <integer>600</integer>
  <key>RunAtLoad</key>
  <true/>
  <key>StandardOutPath</key>
  <string>${BASE}/auto-audit-launchd.out.log</string>
  <key>StandardErrorPath</key>
  <string>${BASE}/auto-audit-launchd.err.log</string>
</dict>
</plist>
PLIST_EOF

launchctl unload "$PLIST" 2>/dev/null || true
launchctl load -w "$PLIST"

{
  echo "# 本机自动巡检审合守护安装结果（方案 1）"
  echo ""
  echo "- 脚本：${SCRIPT}"
  echo "- LaunchAgent：${PLIST}（每 10 分钟巡检一次，已加载启用）"
  echo "- 特性：零 Bot ACU、不碰 Devin Local、不用 Claude、按 SHA 去重不重复审、#251 合入后自动切 #252/#253 基线到 main、尊重 PAUSE 开关"
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
