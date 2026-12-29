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

  local PROMPT="$TASK_DIR/prompt-${NUM}.md"
  cat > "$PROMPT" <<PEOF
你在当前目录处理 supdger/sandadmin 的 PR #${NUM}（分支 ${BRANCH}）。
刚才主干 main 刚合入了 #250、#254、#270、#277，导致本分支与 origin/main 产生合并冲突。

请严格按以下步骤在前台执行（禁止把测试或命令放到后台跑）：
1. 执行 \`git merge origin/main\`，完整解决所有冲突：必须同时保留最新 origin/main 的既有改动（含 #250/#254/#270/#277）和本 PR #${NUM} 的全部核心功能，绝不粗暴丢弃任何一方。
2. 铁律：严禁修改 0015-0040 历史迁移；新增/改动报错文案必须满足 ErrorI18nGateTest；严禁新建 PR，严禁 force-push。
3. ${EXTRA}
4. 如合并后契约/生成物需要同步，运行对应生成或校验命令；然后前台运行 \`bash tools/pre-merge.sh --fast\` 确保全部门禁通过（若有失败当场修绿）。
5. 确认 \`git status\` 干净无未解决冲突标记，用 \`git commit -s\` 完成合并/修复提交（不要 push，外层脚本统一 push）。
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
        git -C "$WORK" -c user.name="supdger" -c user.email="supdger@163.com" commit -s -m "merge: sync origin/main for PR #${NUM}" >> "$TASK_DIR/push-${NUM}.log" 2>&1 || true
      fi
    fi
    if [ "$STATUS" != "conflict_left" ]; then
      local SHA
      SHA=$(git -C "$WORK" rev-parse HEAD)
      if git -C "$WORK" push origin "HEAD:${BRANCH}" >> "$TASK_DIR/push-${NUM}.log" 2>&1; then
        STATUS="pushed (${SHA})"
      else
        STATUS="push_failed"
      fi
    fi
  fi
  echo "$STATUS" > "$TASK_DIR/status-${NUM}.txt"
  rm -rf "$WORK"
}

resolve_pr 280 "feat/1x-mcp-p0-dev-stdio-and-agent-kit-1223" "重点核对 tools/dev-only-paths.txt、phpunit.xml.dist 与 merge-gates.yml，保留 main 新增门禁与 #280 的 5 个 MCP Dev 测试校验。" &
resolve_pr 269 "feat/1x-s11-core-purity-and-release-artifact-checks-1221" "重点核对 merge-gates.yml 与 tools/build-release.sh，保留 main 新增内容并跑通 php tests/purity/run.php。" &
wait

resolve_pr 251 "feat/1x-n01-lifecycle-db-schema-1221" "同时顺手核对第 95 批 Sol 提到的两点（兼容旧版无代次卸载日志恢复；自定义 --plugin-dir 透传到契约构建和校验）是否已闭合，未闭合则一并修完补单测。" &
resolve_pr 258 "feat/1x-n05-contract-build-immutable-assembly-1221" "重点核对与 #254 KernelPaths 合并后的路径与装配入口一致性，确保 php tools/contract-build --check 通过。" &
wait

{
  echo "# 第 108 批：Neon 批量解净 #280 / #269 / #251 / #258 冲突结果"
  echo ""
  echo "- PR #280：$(cat "$TASK_DIR/status-280.txt" 2>/dev/null || echo unknown)"
  echo "- PR #269：$(cat "$TASK_DIR/status-269.txt" 2>/dev/null || echo unknown)"
  echo "- PR #251：$(cat "$TASK_DIR/status-251.txt" 2>/dev/null || echo unknown)"
  echo "- PR #258：$(cat "$TASK_DIR/status-258.txt" 2>/dev/null || echo unknown)"
  echo ""
  echo "## 本机 auto-audit.log 尾"
  tail -n 30 "$HOME/agent-work/assistant/auto-audit.log" 2>/dev/null || true
  echo ""
  echo "## 桌面 cloud-tasks 目录"
  ls -la "$HOME/Desktop/cloud-tasks" 2>/dev/null || true
} > "$TASK_DIR/RESULT.md"
