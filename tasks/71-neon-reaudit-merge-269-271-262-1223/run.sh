#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
AGY="$HOME/.local/bin/agy"
REPO="supdger/sandadmin"
TASK_DIR="$(pwd)"
PRS=(269 271 262)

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
审查标准：
1. 核对改动是否聚焦本 PR 目标（纯净度/发行制品检查门禁、MCP 自举验证或开发 CRUD 契约与生产剔除），无越界改动、无私自触碰 pet_retail/进销存/受保护迁移。
2. 排查是否存在 P0/P1 安全漏洞、权限绕过、逻辑缺陷、假测试、硬编码密钥或与当前 main 冲突的破坏性变更。
3. 若发现某张 PR 已被更新的 MCP P0 方案（#279/#280）完全覆盖或与主干冲突，请明确指出并 REJECT。
4. 无 P0/P1 且 CI 检查通过的 PR 应明确放行。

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
  echo "# PR #269/#271/#262 Gemini 4 Neon 终审与合入主干结果"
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
