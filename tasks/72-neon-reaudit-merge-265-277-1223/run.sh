#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
AGY="$HOME/.local/bin/agy"
REPO="supdger/sandadmin"
TASK_DIR="$(pwd)"
PRS=(265 277)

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
- 若为 #265（插件市场目录规范）：兼容范围是否对齐宿主 PluginPackageManifest（同主版本上下限与 min,max 闭区间）、双库与未退役无环求解、三类工件防路径点段穿越与独立内核信任根公钥校验。
- 若为 #277（开源发行与生产部署基线）：是否彻底清理文档残余 /uploads/ 私有附件直出指引、Compose 首装口令空值/空白/透传与 MySQL 就绪等待闭环、SizeRotatingFileHandler 与 StdoutLogCap 多进程跨进程锁与容量上限保护。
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
    if gh pr checks "$num" -R "$REPO" >> "$TASK_DIR/merge.log" 2>&1; then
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
  echo "# PR #265/#277 Gemini 4 Neon 终审与合入主干结果"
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
