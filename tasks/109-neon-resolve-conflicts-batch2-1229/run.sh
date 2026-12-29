#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
AGY="$HOME/.local/bin/agy"
REPO="supdger/sandadmin"
TASK_DIR="$(pwd)"

resolve_pr() {
  local NUM="$1"
  local BRANCH="$2"
  local EXTRA="$3"
  local WORK="$TASK_DIR/repo-${NUM}"
  rm -rf "$WORK"
  gh repo clone "$REPO" "$WORK" -- --depth=80 > "$TASK_DIR/clone-${NUM}.log" 2>&1
  git -C "$WORK" fetch origin main "$BRANCH" >> "$TASK_DIR/clone-${NUM}.log" 2>&1
  git -C "$WORK" checkout -B "$BRANCH" "origin/$BRANCH" >> "$TASK_DIR/clone-${NUM}.log" 2>&1

  local DESK_NOTE=""
  if [ -f "$HOME/Desktop/cloud-tasks/pr-${NUM}.md" ]; then
    DESK_NOTE=$(cat "$HOME/Desktop/cloud-tasks/pr-${NUM}.md")
  fi

  local PROMPT="$TASK_DIR/prompt-${NUM}.md"
  cat > "$PROMPT" <<PEOF
你在当前目录处理 supdger/sandadmin 的 PR #${NUM}（分支 ${BRANCH}）。
请严格按以下步骤在前台执行（禁止把测试或命令放到后台跑）：
1. 先执行 \`git merge origin/main\`，完整解决所有合并冲突：必须同时保留最新 origin/main 的既有改动和本 PR #${NUM} 的全部核心功能，绝不丢弃任何一方。
2. 铁律：严禁修改 0015-0040 历史迁移；新增/改动报错文案必须满足 ErrorI18nGateTest；严禁新建 PR，严禁 force-push。
3. ${EXTRA}
4. 参考最新自动生成的审回说明（如有 P1 请一并修完补齐单测）：
${DESK_NOTE}
5. 前台运行 \`bash tools/pre-merge.sh --fast\` 确保全部门禁通过（若有失败当场修绿），确认 \`git status\` 干净，用 \`git commit -s\` 提交（不要 push，外层脚本统一 push）。
PEOF

  (cd "$WORK" && "$AGY" \
    --print="$(cat "$PROMPT")" \
    --model gemini-4-neon-medium \
    --print-timeout 1800s) > "$TASK_DIR/neon-${NUM}.log" 2>&1
  local EC=$?
  local STATUS="failed(ec=${EC})"
  if [ "$EC" -eq 0 ]; then
    if [ -f "$WORK/.git/MERGE_HEAD" ] || [ -n "$(git -C "$WORK" status --porcelain)" ]; then
      if ! git -C "$WORK" diff --check >/dev/null 2>&1; then
        STATUS="conflict_left"
      else
        git -C "$WORK" add -A
        git -C "$WORK" -c user.name="supdger" -c user.email="supdger@163.com" commit -s -m "merge: sync origin/main and resolve review items for PR #${NUM}" >> "$TASK_DIR/push-${NUM}.log" 2>&1 || true
      fi
    fi
    if [ "$STATUS" != "conflict_left" ]; then
      git -C "$WORK" fetch origin "$BRANCH" >> "$TASK_DIR/push-${NUM}.log" 2>&1 || true
      local SHA
      SHA=$(git -C "$WORK" rev-parse HEAD)
      if git -C "$WORK" push origin "HEAD:${BRANCH}" >> "$TASK_DIR/push-${NUM}.log" 2>&1; then
        STATUS="pushed (${SHA})"
      else
        STATUS="push_failed ($(tail -n 3 "$TASK_DIR/push-${NUM}.log" | tr '\n' ' '))"
      fi
    fi
  fi
  echo "$STATUS" > "$TASK_DIR/status-${NUM}.txt"
  rm -rf "$WORK"
}

resolve_pr 251 "feat/1x-n01-lifecycle-db-schema-1221" "必须一并闭合并验证 pr-251.md 中的所有 Sol 审回项，确保 0015-0040 未改动且 ErrorI18nGateTest 通过。" &
resolve_pr 278 "feat/1x-core-sys-modules-e2e-polish-1222" "保留 #250 认证安全矩阵与 #278 系统管理前后端闭环改动，确保前端与后端门禁全绿。" &
wait

resolve_pr 259 "feat/1x-n08-plugin-execution-runtime-stream-1221" "保留最新 main 与 N08 插件执行隔离契约，确保 pre-merge --fast 全绿。" &
resolve_pr 261 "feat/1x-n12-production-stability-runtime-closeout-1221" "一并修复 LeasedPdoStatement.php:132-134 返回原生迭代器可能继续持有底层 PDO 连接的 P1，并补单测。" &
wait

{
  echo "# 第 109 批：Neon 续解 #251 / #278 / #259 / #261 结果"
  echo ""
  echo "- PR #251：$(cat "$TASK_DIR/status-251.txt" 2>/dev/null || echo unknown)"
  echo "- PR #278：$(cat "$TASK_DIR/status-278.txt" 2>/dev/null || echo unknown)"
  echo "- PR #259：$(cat "$TASK_DIR/status-259.txt" 2>/dev/null || echo unknown)"
  echo "- PR #261：$(cat "$TASK_DIR/status-261.txt" 2>/dev/null || echo unknown)"
  echo ""
  echo "## 本机 auto-audit.log 尾"
  tail -n 25 "$HOME/agent-work/assistant/auto-audit.log" 2>/dev/null || true
} > "$TASK_DIR/RESULT.md"
