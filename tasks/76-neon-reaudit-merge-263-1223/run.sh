#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
AGY="$HOME/.local/bin/agy"
REPO="supdger/sandadmin"
TASK_DIR="$(pwd)"
PRS=(263)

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
你是 SandAdmin 1.x 的独立终审官（只读评审，本次使用 Gemini 4 Neon）。
PR #263 在上一轮 Neon 终审已通过，但因冲突合入失败；随后已合并最新 origin/main 并新增了停用插件冻结账本拒绝、PostgreSQL 63 字节标识截断清单对齐等修复提交。
请基于最新 PR 元数据与 diff 复核：合并 main 后的冲突解决及新增提交是否无任何 P0/P1 安全、权限或破坏性缺陷；无 P0/P1 且 CI 全绿即明确放行。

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
  echo "# PR #263 解决冲突后 Gemini 4 Neon 复审与合入主干结果"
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
