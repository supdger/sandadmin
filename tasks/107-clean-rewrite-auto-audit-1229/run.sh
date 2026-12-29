#!/bin/bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/auto-audit.sh"
TASK_DIR="$(pwd)"

mkdir -p "$BASE" "$HOME/Desktop/cloud-tasks/已贴出"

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

mkdir -p "$CLOUD_DIR/已贴出"
touch "$SEEN" "$NEON_FAIL"

log() {
  echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*" >> "$LOG"
}

write_cloud_task() {
  local NUM="$1"
  local BRANCH="$2"
  local AUDITOR="$3"
  local BODY="$4"
  local BASE_SHA="${5:-}"
  mkdir -p "$CLOUD_DIR/已贴出"
  cat > "$CLOUD_DIR/pr-${NUM}.md" <<TASK_EOF
<!-- base_sha: ${BASE_SHA} -->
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
  local OPEN_JSON MERGED_JSON MERGED_CNT
  OPEN_JSON=$(gh pr list -R "$REPO" --state open --limit 50 --json number,title,baseRefName,headRefName,headRefOid,mergeable,statusCheckRollup 2>/dev/null || echo "[]")
  MERGED_JSON=$(gh pr list -R "$REPO" --state merged --limit 80 --json number 2>/dev/null || echo "[]")
  MERGED_CNT=$(MERGED_JSON="$MERGED_JSON" python3 -c 'import json, os; d = json.loads(os.environ.get("MERGED_JSON", "[]")); print(sum(1 for x in d if x["number"] >= 250 and x["number"] != 262))' 2>/dev/null || echo "?")

  OPEN_JSON="$OPEN_JSON" python3 - "$PROGRESS" "$CLOUD_DIR" "$MERGED_CNT" <<'PYEOF'
import datetime, json, os, re, shutil, sys

progress_path, cloud_dir, merged_cnt = sys.argv[1], sys.argv[2], sys.argv[3]
arch_dir = os.path.join(cloud_dir, "已贴出")
os.makedirs(arch_dir, exist_ok=True)

data = [p for p in json.loads(os.environ.get("OPEN_JSON", "[]")) if p["number"] >= 250 and p["number"] != 262]
data.sort(key=lambda x: x["number"])

open_sha = {p["number"]: p.get("headRefOid", "") for p in data}
for fn in os.listdir(cloud_dir):
    if fn.startswith("pr-") and fn.endswith(".md"):
        fp = os.path.join(cloud_dir, fn)
        try:
            n = int(fn[3:-3])
            if n not in open_sha:
                os.remove(fp)
            else:
                txt = open(fp, encoding="utf-8", errors="ignore").read(300)
                m = re.search(r"<!--\s*base_sha:\s*([0-9a-f]+)\s*-->", txt)
                if m and open_sha[n] and m.group(1) != open_sha[n]:
                    shutil.move(fp, os.path.join(arch_dir, f"pr-{n}-{m.group(1)[:7]}.md"))
        except Exception:
            pass

for p in data:
    num = p["number"]
    if p.get("baseRefName") != "main":
        continue
    sha = p.get("headRefOid", "")
    short = sha[:7]
    fp = os.path.join(cloud_dir, f"pr-{num}.md")
    arch_fp = os.path.join(arch_dir, f"pr-{num}-{short}.md")
    manual_arch_fp = os.path.join(arch_dir, f"pr-{num}.md")
    manual_same_sha = False
    if os.path.exists(manual_arch_fp):
        mtxt = open(manual_arch_fp, encoding="utf-8", errors="ignore").read(300)
        mm = re.search(r"<!--\s*base_sha:\s*([0-9a-f]+)\s*-->", mtxt)
        if (not mm) or (not sha) or (mm.group(1) == sha):
            manual_same_sha = True
    if os.path.exists(fp) or (short and os.path.exists(arch_fp)) or manual_same_sha:
        continue
    checks = p.get("statusCheckRollup") or []
    failed_names = [
        (c.get("name") or c.get("context") or "CI")
        for c in checks
        if (c.get("conclusion") or "").upper() in ("FAILURE", "ERROR", "TIMED_OUT", "CANCELLED")
    ]
    is_conflict = (p.get("mergeable") == "CONFLICTING")
    if not is_conflict and not failed_names:
        continue
    reasons = []
    if is_conflict:
        reasons.append("与最新 `origin/main` 存在合并冲突，需先执行 `git merge origin/main` 解净冲突并保留主干既有改动。")
    if failed_names:
        reasons.append("以下远端 CI 门禁失败，需拉取失败日志并全部修绿：" + "、".join(sorted(set(failed_names))) + "。")
    branch = p.get("headRefName", "")
    content = (
        f"<!-- base_sha: {sha} -->\n"
        f"# 云端免费位返修任务：PR #{num}（本机自动生成，直接整份复制粘贴）\n\n"
        f"- 仓库：`supdger/sandadmin`\n"
        f"- 目标分支：`{branch}`（关联 PR https://github.com/supdger/sandadmin/pull/{num} ）\n"
        f"- 标题：{p.get('title', '')}\n"
        f"- 铁律：原分支追加 `git commit -s` DCO 提交并推送，禁止新建 PR，禁止 force-push，严禁修改 0015-0040 历史迁移，新增报错文案必须满足 `ErrorI18nGateTest` 门禁。\n\n"
        f"## 当前需要修通的阻断\n\n"
        + "\n".join(f"- {r}" for r in reasons)
        + "\n\n## 验收与交付\n"
        f"1. 检出 `{branch}`，合入最新 `origin/main` 并解决所有冲突；查看最新失败 CI 日志及 PR 审查意见并全部修绿。\n"
        f"2. 补齐对应回归测试，本地跑通相关测试、`phpstan` 与 `bash tools/pre-merge.sh --fast`。\n"
        f"3. 执行 `git commit -s` 追加提交并推送到 `{branch}`（推送后本机守护会自动复审并合入 `main`）。\n"
    )
    with open(fp, "w", encoding="utf-8") as f:
        f.write(content)

lines = [
    "# SandAdmin 1.x 收尾实时进度表（本机零额度自动更新）",
    "",
    f"- 更新时间：{datetime.datetime.now().strftime('%Y-%m-%d %H:%M:%S')}",
    f"- 1.x 收尾系列（#250 起，不含已替代的 #262）：**已合入 `main` {merged_cnt} 张，剩余 open {len(data)} 张**",
    f"- 现成云端返修任务稿目录：`{cloud_dir}`",
    "",
    "| PR | 基线 | 冲突状态 | CI 状态 | 桌面云端任务稿 | 标题 |",
    "| --- | --- | --- | --- | --- | --- |",
]
for p in data:
    num = p["number"]
    base = p["baseRefName"]
    m = "无冲突" if p["mergeable"] == "MERGEABLE" else ("有冲突" if p["mergeable"] == "CONFLICTING" else str(p["mergeable"]))
    checks = p.get("statusCheckRollup") or []
    fails = sum(1 for c in checks if (c.get("conclusion") or "").upper() in ("FAILURE", "ERROR", "TIMED_OUT", "CANCELLED"))
    pends = sum(1 for c in checks if (c.get("status") or "").upper() in ("IN_PROGRESS", "QUEUED", "PENDING"))
    ci = f"失败({fails})" if fails else (f"运行中({pends})" if pends else (f"全绿({len(checks)})" if checks else "未知"))
    tf = f"待贴(pr-{num}.md)" if os.path.exists(os.path.join(cloud_dir, f"pr-{num}.md")) else "无"
    title = p["title"].replace("|", "/")[:42]
    lines.append(f"| #{num} | `{base}` | {m} | {ci} | {tf} | {title} |")

with open(progress_path, "w", encoding="utf-8") as f:
    f.write("\n".join(lines) + "\n")
PYEOF
}

log "=== patrol started ==="
update_progress_file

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

# 2. 扫描全绿无冲突未审过的 PR（优先 #251 和 #280）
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
done < <(PRS_JSON="$PRS_JSON" python3 -c '
import json, os
data = json.loads(os.environ.get("PRS_JSON", "[]"))
priority = {251: 0, 280: 1, 258: 2, 261: 3, 259: 4}
for pr in sorted(data, key=lambda x: (priority.get(x["number"], 100), x["number"])):
    print("\t".join([str(pr["number"]), str(pr["baseRefName"]), str(pr["mergeable"]), str(pr["headRefOid"]), str(pr["headRefName"])]))
')

log "queued neon=${#NEON_BATCH[@]} sol=${#SOL_BATCH[@]}"

if [ "${#NEON_BATCH[@]}" -eq 0 ] && [ "${#SOL_BATCH[@]}" -eq 0 ]; then
  exit 0
fi

WORK="$BASE/auto-audit-work"
rm -rf "$WORK"
mkdir -p "$WORK"
MERGED=()
REJECTED=()
SUMMARY_BODY=""

# 3. 跑 Neon 批次（外围 PR，零 GPT 额度）
if [ "${#NEON_BATCH[@]}" -gt 0 ] && [ -x "$AGY" ]; then
  gh repo clone "$REPO" "$WORK/repo-neon" -- --depth=60 >/dev/null 2>&1
  git -C "$WORK/repo-neon" fetch origin main >/dev/null 2>&1
  for item in "${NEON_BATCH[@]}"; do
    IFS='|' read -r NUM SHA HEAD_REF <<< "$item"
    log "Neon auditing #${NUM} (${SHA:0:7})"
    git -C "$WORK/repo-neon" fetch origin "pull/${NUM}/head:pr-${NUM}" >/dev/null 2>&1 || continue
    PROMPT="只读终审 supdger/sandadmin PR #${NUM}（当前目录 ./repo-neon，分支 pr-${NUM} 对照 origin/main）。不得修改任何文件。请基于真实 git diff 审查是否存在 P0/P1 安全、数据、崩溃或门禁问题。第一行严格输出 VERDICT: APPROVE 或 VERDICT: REJECT，随后简明列出核验结论或精确文件行号 P1。"
    OUT=$(cd "$WORK" && "$AGY" --print="$PROMPT" --model gemini-4-neon-medium --print-timeout 600s 2>&1 || true)
    VERDICT=$(echo "$OUT" | grep -m1 '^VERDICT:' || echo "VERDICT: REJECT")
    echo "${NUM}:${SHA}" >> "$SEEN"
    if echo "$VERDICT" | grep -q 'VERDICT: APPROVE'; then
      if gh pr checks "$NUM" -R "$REPO" >/dev/null 2>&1 && gh pr merge "$NUM" -R "$REPO" --squash --delete-branch=false >> "$LOG" 2>&1; then
        MERGED+=("#${NUM}(Neon)")
        rm -f "$CLOUD_DIR/pr-${NUM}.md"
        log "MERGED #${NUM} via Neon (${SHA:0:7})"
      else
        REJECTED+=("#${NUM}(Neon_merge_failed)")
      fi
    else
      echo "$NUM" >> "$NEON_FAIL"
      REJECTED+=("#${NUM}(Neon_reject->escalate_Sol)")
      write_cloud_task "$NUM" "$HEAD_REF" "Gemini 4 Neon" "$(echo "$OUT" | tail -n 50)" "$SHA"
      log "REJECTED #${NUM} via Neon (${SHA:0:7})"
    fi
    SUMMARY_BODY+=$'\n'"### PR #${NUM} (Neon · ${SHA:0:7})"$'\n'"${VERDICT}"$'\n'
  done
  rm -rf "$WORK/repo-neon"
fi

# 4. 跑 Sol 批次（核心 PR，每批最多 3 张）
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
  log "Sol auditing batch: ${NUMS_LIST}"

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
      write_cloud_task "$NUM" "$HEAD_REF" "Codex Sol" "$SOL_REPORT_TEXT" "$SHA"
      log "REJECTED #${NUM} via Sol"
    fi
  done

  SUMMARY_BODY+=$'\n'"## Sol 批次 (${NUMS_LIST})"$'\n'"- 审定顺序：${ORDER_LINE}"$'\n'
  SUMMARY_BODY+=$'\n'"$(echo "$SOL_REPORT_TEXT" | head -n 60)"$'\n'
  rm -rf "$WORK/repo"
fi

# 5. 更新桌面实时进度表并同步快照回 assistant-queue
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
bash -n "$SCRIPT"

# 立刻后台触发第一轮真实审合（优先审 #251、#280、#258 与外围 #269/#270/#277）
nohup "$SCRIPT" >/dev/null 2>&1 &
sleep 8

{
  echo "# 重写并自检本机自动审合守护（第 107 批）"
  echo ""
  echo "- bash -n 语法检查：PASS"
  echo "- 刚启动的 auto-audit.log 尾："
  tail -n 15 "$BASE/auto-audit.log" 2>&1 || true
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
