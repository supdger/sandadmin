#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
AGY="$HOME/.local/bin/agy"
REPO="supdger/sandadmin"
TASK_DIR="$(pwd)"

fix_pr() {
  local NUM="$1"
  local BRANCH="$2"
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
刚才主干 main 刚合入了 #281（升级 server/composer.lock 的 nesbot/carbon 修复全局 dependency-audit）。

请严格按以下步骤在前台执行（禁止后台任务）：
1. 执行 \`git merge origin/main\`，解决所有冲突并保留最新 main（含 #281 的 composer.lock）和本 PR #${NUM} 的全部核心功能。
2. 逐条核对并闭合下方最新审回单中的所有 P1 与失败 CI 项（如审回单指出具体文件行号问题，必须修复并补齐对应回归单测）：
${DESK_NOTE}
3. 铁律：严禁修改 0015-0040 历史迁移；新增/改动报错文案必须通过 ErrorI18nGateTest；严禁新建 PR，严禁 force-push。
4. 前台运行 \`bash tools/pre-merge.sh --fast\` 与 \`(cd server && composer audit --locked)\`，确保全部门禁全绿。
5. 确认 \`git status\` 干净，用 \`git commit -s\` 完成提交（不要 push，外层脚本统一 push）。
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
        git -C "$WORK" -c user.name="supdger" -c user.email="supdger@163.com" commit -s -m "fix: sync main (#281) and address review findings for PR #${NUM}" >> "$TASK_DIR/push-${NUM}.log" 2>&1 || true
      fi
    fi
    if [ "$STATUS" != "conflict_left" ]; then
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

fix_pr 280 "feat/1x-mcp-p0-dev-stdio-and-agent-kit-1223" &
fix_pr 251 "feat/1x-n01-lifecycle-db-schema-1221" &
wait

fix_pr 258 "feat/1x-n05-contract-build-immutable-assembly-1221" &
fix_pr 269 "feat/1x-s11-core-purity-and-release-artifact-checks-1221" &
wait

{
  echo "# 第 111 批：同步 #281 并按审回单修复 #280 / #251 / #258 / #269 结果"
  echo ""
  echo "- PR #280：$(cat "$TASK_DIR/status-280.txt" 2>/dev/null || echo unknown)"
  echo "- PR #251：$(cat "$TASK_DIR/status-251.txt" 2>/dev/null || echo unknown)"
  echo "- PR #258：$(cat "$TASK_DIR/status-258.txt" 2>/dev/null || echo unknown)"
  echo "- PR #269：$(cat "$TASK_DIR/status-269.txt" 2>/dev/null || echo unknown)"
  echo ""
  echo "## 本机 auto-audit.log 尾"
  tail -n 30 "$HOME/agent-work/assistant/auto-audit.log" 2>/dev/null || true
} > "$TASK_DIR/RESULT.md"
