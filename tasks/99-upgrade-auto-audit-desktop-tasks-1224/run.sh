#!/bin/bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/auto-audit.sh"
TASK_DIR="$(pwd)"

mkdir -p "$BASE" "$HOME/Desktop/cloud-tasks"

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
PROGRESS="$HOME/Desktop/sandadmin-progress.md"
CLOUD_DIR="$HOME/Desktop/cloud-tasks"
REPO="supdger/sandadmin"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
AGY="$HOME/.local/bin/agy"

[ -f "$QDIR/PAUSE" ] && exit 0

if ! mkdir "$LOCKDIR" 2>/dev/null; then
  if [ -n "$(find "$LOCKDIR" -maxdepth 0 -mmin +120 2>/dev/null)" ]; then
    rm -rf "$LOCKDIR"
    mkdir "$LOCKDIR" 2>/dev/null || exit 0
  else
    exit 0
  fi
fi
trap 'rm -rf "$LOCKDIR"' EXIT

mkdir -p "$CLOUD_DIR"
touch "$SEEN" "$NEON_FAIL"

log() {
  echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*" >> "$LOG"
}

write_cloud_task() {
  local NUM="$1"
  local BRANCH="$2"
  local AUDITOR="$3"
  local BODY="$4"
  cat > "$CLOUD_DIR/pr-${NUM}.md" <<TASK_EOF
# 云端免费位返修任务：PR #${NUM}（${AUDITOR} 审后自动生成）

- 仓库：\`${REPO}\`
- 目标分支：\`${BRANCH}\`（关联 PR https://github.com/${REPO}/pull/${NUM} ）
- 生成时间：$(date '+%Y-%m-%d %H:%M:%S %Z')
- 铁律：原分支追加 \`git commit -s\` DCO 提交并推送，禁止新建 PR，禁止 force-push，严禁修改 0015-0040 历史迁移，所有新增报错文案必须满足 \`ErrorI18nGateTest\` 门禁。

## ${AUDITOR} 退回原因与必须清零的 P1

${BODY}

## 验收与交付
1. 针对上述每处 P1 补齐确定性回归测试，在本地跑通相关测试、\`phpstan\` 与 \`bash tools/pre-merge.sh --fast\`。
2. 如有与最新 \`origin/main\` 冲突，先 \`git merge origin/main\` 解干净并保留主干既有功能。
3. 执行 \`git commit -s\` 追加提交并推送到 \`${BRANCH}\`（推送后本机守护会在 CI 全绿时自动复审合入）。
TASK_EOF
}

update_progress_file() {
  local OPEN_JSON MERGED_CNT
  OPEN_JSON=$(gh pr list -R "$REPO" --state open --limit 50 --json number,title,baseRefName,headRefName,mergeable,statusCheckRollup 2>/dev/null || echo "[]")
  MERGED_CNT=$(gh pr list -R "$REPO" --state merged --limit 60 --json number 2>/dev/null | python3 -c 'import json,sys; d=json.load(sys.stdin); print(sum(1 for x in d if x["number"]>=250 and x["number"]!=262))' 2>/dev/null || echo "?")

  python3 - "$PROGRESS" "$CLOUD_DIR" "$MERGED_CNT" <<'PYEOF' <<< "$OPEN_JSON"
import json, os, sys, datetime
progress_path, cloud_dir, merged_cnt = sys.argv[1], sys.argv[2], sys.argv[3]
data = [p for p in json.load(sys.stdin) if p["number"] >= 250 and p["number"] != 262]
data.sort(key=lambda x: x["number"])

# 清理已不在 open 列表里的过期任务稿
open_nums = {p["number"] for p in data}
for fn in os.listdir(cloud_dir):
    if fn.startswith("pr-") and fn.endswith(".md"):
        try:
            n = int(fn[3:-3])
            if n not in open_nums:
                os.remove(os.path.join(cloud_dir, fn))
        except Exception:
            pass

lines = [
    "# SandAdmin 1.x 收尾实时进度表（本机零额度自动更新）",
    "",
    f"- 更新时间：{datetime.datetime.now().strftime('%Y-%m-%d %H:%M:%S')}",
    f"- 1.x 收尾系列（#250 起，不含已废弃 #262）：**已合入 `main` {merged_cnt} 张，剩余 open {len(data)} 张**",
    f"- 现成云端返修任务稿目录：`{cloud_dir}`",
    "",
    "| PR | 基线 | 冲突状态 | CI 状态 | 桌面云端任务稿 | 标题 |",
    "| --- | --- | --- | --- | --- | --- |",
]
for p in data:
    num = p["number"]
    base = p["baseRefName"]
    m = "无冲突" if p["mergeable"] == "MERGEABLE" else ("有冲突" if p["mergeable"] == "CONFLICTING" else p["mergeable"])
    checks = p.get("statusCheckRollup") or []
    fails = sum(1 for c in checks if (c.get("conclusion") or "").upper() in ("FAILURE","ERROR","TIMED_OUT","CANCELLED"))
    pends = sum(1 for c in checks if (c.get("status") or "").upper() in ("IN_PROGRESS","QUEUED","PENDING"))
    if fails > 0:
        ci = f"失败({fails})"
    elif pends > 0:
        ci = f"运行中({pends})"
    elif len(checks) > 0:
        ci = f"全绿({len(checks)})"
    else:
        ci = "未知"
    tf = f"pr-{num}.md" if os.path.exists(os.path.join(cloud_dir, f"pr-{num}.md")) else "无"
    title = p["title"].replace("|", "/")[:42]
    lines.append(f"| #{num} | `{base}` | {m} | {ci} | {tf} | {title} |")

with open(progress_path, "w", encoding="utf-8") as f:
    f.write("\n".join(lines) + "\n")
PYEOF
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

# 2. 扫描全绿无冲突未审过的 PR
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
  if ! gh pr checks "$NUM" -R "$REPO" >/dev/null 2>&1; then
    continue
  fi
  IS_PERIPHERAL=0
  case "$NUM" in
    269|270|277) IS_PERIPHERAL=1 ;;
  esac
  if [ "$IS_PERIPHERAL" -eq 1 ] && ! grep -qx "$NUM" "$NEON_FAIL" 2>/dev/null; then
    if [ "${#NEON_BATCH[@]}" -lt 3 ]; then
      NEON_BATCH+=("${NUM}|${SHA}|${HEAD_REF}")
    fi
  else
    if [ "${#SOL_BATCH[@]}" -lt 3 ]; then
      SOL_BATCH+=("${NUM}|${SHA}|${HEAD_REF}")
    fi
  fi
done < <(python3 -c '
import json, sys
data = json.load(sys.stdin)
for pr in sorted(data, key=lambda x: x["number"]):
    print(f"{pr[\"number\"]}\t{pr[\"baseRefName\"]}\t{pr[\"mergeable\"]}\t{pr[\"headRefOid\"]}\t{pr[\"headRefName\"]}")
' <<< "$PRS_JSON")

if [ "${#NEON_BATCH[@]}" -eq 0 ] && [ "${#SOL_BATCH[@]}" -eq 0 ]; then
  update_progress_file
  exit 0
fi

WORK="$BASE/auto-audit-work"
rm -rf "$WORK"
mkdir -p "$WORK"
MERGED=()
REJECTED=()
SUMMARY_BODY=""

# 3. 跑 Neon 批次
if [ "${#NEON_BATCH[@]}" -gt 0 ] && [ -x "$AGY" ]; then
  gh repo clone "$REPO" "$WORK/repo-neon" -- --depth=60 >/dev/null 2>&1
  git -C "$WORK/repo-neon" fetch origin main >/dev/null 2>&1
  for item in "${NEON_BATCH[@]}"; do
    IFS='|' read -r NUM SHA HEAD_REF <<< "$item"
    git -C "$WORK/repo-neon" fetch origin "pull/${NUM}/head:pr-${NUM}" >/dev/null 2>&1 || continue
    PROMPT="只读终审 supdger/sandadmin PR #${NUM}（当前目录 ./repo-neon，分支 pr-${NUM} 对照 origin/main）。不得修改任何文件。请基于真实 git diff 审查是否存在 P0/P1 安全、数据、崩溃或门禁问题。第一行严格输出 VERDICT: APPROVE 或 VERDICT: REJECT，随后简明列出核验结论或精确文件行号 P1。"
    OUT=$(cd "$WORK" && "$AGY" --print="$PROMPT" --model gemini-4-neon-medium --print-timeout 600s 2>&1 || true)
    VERDICT=$(echo "$OUT" | grep -m1 '^VERDICT:' || echo "VERDICT: REJECT")
    echo "${NUM}:${SHA}" >> "$SEEN"
    if echo "$VERDICT" | grep -q 'VERDICT: APPROVE'; then
      if gh pr checks "$NUM" -R "$REPO" >/dev/null 2>&1 && gh pr merge "$NUM" -R "$REPO" --squash --delete-branch=false >> "$LOG" 2>&1; then
        MERGED+=("#${NUM}(Neon)")
        rm -f "$CLOUD_DIR/pr-${NUM}.md"
        log "MERGED #${NUM} via Neon (${SHA})"
      else
        REJECTED+=("#${NUM}(Neon_merge_failed)")
      fi
    else
      echo "$NUM" >> "$NEON_FAIL"
      REJECTED+=("#${NUM}(Neon_reject->escalate_Sol)")
      write_cloud_task "$NUM" "$HEAD_REF" "Gemini 4 Neon" "$(echo "$OUT" | tail -n 50)"
      log "REJECTED #${NUM} via Neon (${SHA}) -> wrote Desktop/cloud-tasks/pr-${NUM}.md"
    fi
    SUMMARY_BODY+=$'\n'"### PR #${NUM} (Neon · ${SHA:0:7})"$'\n'"${VERDICT}"$'\n'
  done
  rm -rf "$WORK/repo-neon"
fi

# 4. 跑 Sol 批次
if [ "${#SOL_BATCH[@]}" -gt 0 ] && [ -x "$CODEX" ]; then
  gh repo clone "$REPO" "$WORK/repo" -- --depth=80 >/dev/null 2>&1
  git -C "$WORK/repo" fetch origin main >/dev/null 2>&1
  NUMS_LIST=""
  for item in "${SOL_BATCH[@]}"; do
    IFS='|' read -r NUM SHA HEAD_REF <<< "$item"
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
    IFS='|' read -r NUM SHA HEAD_REF <<< "$item"
    echo "${NUM}:${SHA}" >> "$SEEN"
  done

  SOL_REPORT_TEXT=$(cat "$WORK/sol-report.md" 2>/dev/null || tail -n 50 "$WORK/sol-stdout.log")
  ORDER_LINE=$(grep -m1 '^MERGE_ORDER:' "$WORK/sol-report.md" 2>/dev/null || echo "MERGE_ORDER: NONE")
  ORDER_VAL=$(echo "$ORDER_LINE" | sed 's/^MERGE_ORDER:[[:space:]]*//')
  if [ "$SOL_EC" -eq 0 ] && [ "$ORDER_VAL" != "NONE" ] && [ -n "$ORDER_VAL" ]; then
    for num in $ORDER_VAL; do
      if ! [[ "$num" =~ ^[0-9]+$ ]]; then continue; fi
      if gh pr checks "$num" -R "$REPO" >/dev/null 2>&1 && gh pr merge "$num" -R "$REPO" --squash --delete-branch=false >> "$LOG" 2>&1; then
        MERGED+=("#${num}(Sol)")
        rm -f "$CLOUD_DIR/pr-${num}.md"
        log "MERGED #${num} via Sol"
      else
        REJECTED+=("#${num}(Sol_merge_failed)")
      fi
    done
  fi
  for item in "${SOL_BATCH[@]}"; do
    IFS='|' read -r NUM SHA HEAD_REF <<< "$item"
    if ! echo " $ORDER_VAL " | grep -q " ${NUM} "; then
      REJECTED+=("#${NUM}(Sol_reject)")
      write_cloud_task "$NUM" "$HEAD_REF" "Codex Sol" "$SOL_REPORT_TEXT"
      log "REJECTED #${NUM} via Sol -> wrote Desktop/cloud-tasks/pr-${NUM}.md"
    fi
  done

  SUMMARY_BODY+=$'\n'"## Sol 批次 (${NUMS_LIST})"$'\n'"- 审定顺序：${ORDER_LINE}"$'\n'
  SUMMARY_BODY+=$'\n'"$(echo "$SOL_REPORT_TEXT" | head -n 60)"$'\n'
  rm -rf "$WORK/repo"
fi

# 5. 更新桌面实时进度表 & 同步快照回 assistant-queue
update_progress_file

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

# 立刻异步刷一次桌面进度表（不阻塞本次安装完成）
nohup "$SCRIPT" >/dev/null 2>&1 &

{
  echo "# 本机自动巡检审合升级结果（零额度桌面进度表 + 自动云端任务稿）"
  echo ""
  echo "- 已升级脚本：${SCRIPT}"
  echo "- 桌面实时进度表：~/Desktop/sandadmin-progress.md（每 10 分钟自动刷新）"
  echo "- 桌面现成云端任务稿目录：~/Desktop/cloud-tasks/（每次 Sol/Neon 打回自动生成 pr-<编号>.md，合入后自动清理）"
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
