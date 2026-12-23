#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
AGY="$HOME/.local/bin/agy"
REPO="supdger/sandadmin"
TASK_DIR="$(pwd)"
PRS=(263 272)

mkdir -p "$TASK_DIR/prs"
MERGED=()
REJECTED=()
FAILED_MERGE=()
SKIPPED=()

for num in "${PRS[@]}"; do
  STATE=$(gh pr view "$num" -R "$REPO" --json state -q .state 2>/dev/null || echo "")
  if [ "$STATE" != "OPEN" ]; then
    SKIPPED+=("#${num}(state:${STATE:-unknown})")
    continue
  fi

  {
    gh pr view "$num" -R "$REPO" --json number,title,state,mergeable,headRefName,baseRefName,statusCheckRollup 2>&1
    echo "--- CHECKS ---"
    gh pr checks "$num" -R "$REPO" 2>&1 || true
  } > "$TASK_DIR/prs/pr-${num}.meta.txt"
  gh pr diff "$num" -R "$REPO" > "$TASK_DIR/prs/pr-${num}.diff" 2>&1 || true

  cat > "$TASK_DIR/prs/prompt-${num}.txt" <<EOF
你是 SandAdmin 1.x 的独立终审官（只读评审，本次使用 Gemini 4 Neon）。请基于下面的真实 PR 元数据与 diff 审查 PR #${num}：
重点复核上一轮 Sol 终审打回的阻断项是否全部闭环：
- 若为 #263（插件脚手架与探针插件）：生成路由是否接入宿主会话、RBAC 和插件启用态门禁（匿名 401、无权 403、有权 200、停用拒绝）；模板 manifest 是否补齐 kernel_api_max 并对齐真实 PluginPackageManifest 与 PackageArchive；双库（PG/MySQL）迁移清单是否完整且走通真实 MigrationSchema 升级/回退/再升级闭环。
- 若为 #272（开箱安装与生产部署交付包）：PostgreSQL 初始化超级账号与常驻业务账号是否分离（业务账号 rolsuper=false）；默认部署是否回环绑定禁止 0.0.0.0 明文暴露 8080/8791；裸机生产安装和升级是否使用正式生产制品不启动开发构建；升级是否先执行受控迁移和 /health/ready 且迁移失败阻断新版接流量。
同时排查任何新引入的 P0/P1 安全、权限或破坏性缺陷；无 P0/P1 且 CI 全绿即明确放行。

输出格式硬要求：
- 第一行必须严格输出：VERDICT: APPROVE 或 VERDICT: REJECT
- 随后简洁列出审查结论；若 REJECT，按条给出精确的文件路径、行号、缺陷原因和最小验收标准。

--- META ---
$(cat "$TASK_DIR/prs/pr-${num}.meta.txt")

--- DIFF (truncated to 120KB if larger) ---
$(head -c 120000 "$TASK_DIR/prs/pr-${num}.diff")
EOF

  "$AGY" --print="$(cat "$TASK_DIR/prs/prompt-${num}.txt")" --model gemini-4-neon-medium --print-timeout 300s > "$TASK_DIR/prs/report-${num}.md" 2> "$TASK_DIR/prs/run-${num}.log"
  RC=$?

  if [ "$RC" -eq 0 ] && grep -qE '^VERDICT:[[:space:]]*APPROVE' "$TASK_DIR/prs/report-${num}.md" 2>/dev/null; then
    CHECK_OK=0
    for try in $(seq 1 20); do
      gh pr checks "$num" -R "$REPO" >> "$TASK_DIR/merge.log" 2>&1
      CEC=$?
      if [ "$CEC" -eq 0 ]; then
        CHECK_OK=1
        break
      elif [ "$CEC" -eq 8 ]; then
        echo "[$(date)] PR #${num} checks pending, retry ${try}/20..." >> "$TASK_DIR/merge.log"
        sleep 30
      else
        break
      fi
    done
    if [ "$CHECK_OK" -eq 1 ]; then
      if gh pr merge "$num" -R "$REPO" --squash --delete-branch=false >> "$TASK_DIR/merge.log" 2>&1; then
        MERGED+=("#${num}")
      else
        FAILED_MERGE+=("#${num}(merge_failed)")
      fi
    else
      SKIPPED+=("#${num}(checks_not_green)")
    fi
  else
    REJECTED+=("#${num}(rc:${RC})")
  fi
done

{
  echo "# PR #263/#272 Gemini 4 Neon 终审与合入主干结果"
  echo ""
  echo "- 实际合入主干：${MERGED[*]:-无}"
  echo "- 退回返修：${REJECTED[*]:-无}"
  echo "- 合入失败：${FAILED_MERGE[*]:-无}"
  echo "- 跳过项：${SKIPPED[*]:-无}"
  echo ""
  for num in "${PRS[@]}"; do
    if [ -f "$TASK_DIR/prs/report-${num}.md" ]; then
      echo "---"
      echo ""
      echo "## PR #${num}"
      echo ""
      cat "$TASK_DIR/prs/report-${num}.md"
      echo ""
    fi
  done
  if [ -s "$TASK_DIR/merge.log" ]; then
    echo "---"
    echo ""
    echo "## Merge Log"
    echo '```'
    tail -n 60 "$TASK_DIR/merge.log"
    echo '```'
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"

rm -rf "$TASK_DIR/prs"
