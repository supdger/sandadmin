#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
REPO="supdger/sandadmin"
B280="feat/1x-mcp-p0-dev-stdio-and-agent-kit-1223"
B259="feat/1x-n08-plugin-execution-runtime-stream-1221"
TASK_DIR="$(pwd)"

fix_one() {
  local NUM="$1"
  local BRANCH="$2"
  local PROMPT_FILE="$3"
  local WORK="$TASK_DIR/fix-${NUM}"
  rm -rf "$WORK"
  gh repo clone "$REPO" "$WORK" -- --depth=80 > "$TASK_DIR/clone-${NUM}.log" 2>&1
  git -C "$WORK" fetch origin main "$BRANCH" >> "$TASK_DIR/clone-${NUM}.log" 2>&1
  git -C "$WORK" checkout -B "$BRANCH" "origin/$BRANCH" >> "$TASK_DIR/clone-${NUM}.log" 2>&1

  (cd "$WORK" && "$CODEX" exec \
    --skip-git-repo-check \
    --model gpt-6.3-astra \
    -c model_reasoning_effort=high \
    --sandbox workspace-write \
    -o "$TASK_DIR/astra-${NUM}.md" \
    - < "$PROMPT_FILE") > "$TASK_DIR/astra-${NUM}.log" 2>&1
  local EC=$?
  local STATUS="failed(ec=${EC})"
  if [ "$EC" -eq 0 ]; then
    if [ -n "$(git -C "$WORK" status --porcelain)" ]; then
      git -C "$WORK" add -A
      git -C "$WORK" -c user.name="supdger" -c user.email="supdger@163.com" commit -s -m "fix: close final Sol P1 on PR #${NUM} and sync main" >> "$TASK_DIR/push-${NUM}.log" 2>&1 || true
    fi
    local SHA
    SHA=$(git -C "$WORK" rev-parse HEAD)
    if git -C "$WORK" push origin "HEAD:${BRANCH}" >> "$TASK_DIR/push-${NUM}.log" 2>&1; then
      STATUS="pushed (${SHA})"
    else
      STATUS="push_failed"
    fi
  fi
  echo "$STATUS" > "$TASK_DIR/status-${NUM}.txt"
  rm -rf "$WORK"
}

cat > "$TASK_DIR/prompt-280.md" <<'EOF'
你现在在当前目录（PR #280 分支 `feat/1x-mcp-p0-dev-stdio-and-agent-kit-1223`）完成最后 2 件事即可直接合入 main：

1. **合入最新 `origin/main`（含刚合入的 #279）解决 2 处测试配置冲突**：
   - 执行 `git merge origin/main`，在 `.github/workflows/merge-gates.yml` 与 `server/plugin/sandadmin/phpunit.xml.dist` 中**同时保留** #279 的 `Mcp/Contract` 测试目录与显式执行步骤，以及 #280 的 `Mcp/Dev` 测试目录与测试发现检查步骤。
2. **修复第 92 批 Sol 唯一的 1 处 P1（`DevWriteGuard.php:341–353,404`）**：
   - 最终复核与向目标写入之间不得在目录被移走/替换后仍向原句柄写入（目录句柄和 flock 无法阻止目录移动）。
   - 修复：在提交阶段采用路径绑定的原子发布/校验机制，确保最终复核后目录被移动或替换时，原目录、移走目录和替代目录均无任何写入；补齐对应确定性回归测试（断言三处目录均无写入）。
3. 跑通可用 PHPUnit（`tests/Unit/Mcp/Dev` 与 `tests/Unit/Mcp/Contract`）、PHPStan 与 `git diff --check`，用 `git commit -s` 提交。
EOF

cat > "$TASK_DIR/prompt-259.md" <<'EOF'
你现在在当前目录（PR #259 分支 `feat/1x-n08-plugin-execution-runtime-stream-1221`）修复第 92 批 Sol 唯一的 1 处 P1，并确保与最新 `origin/main` 无冲突：

1. **修复 P1（`PluginExecutionCatalog.php:295–306,358`）**：
   - 不要每次读取代次时重新计算回调指纹或实时读磁盘文件（原地升级后仍持有旧回调的 Worker 会误报出新代次）。
   - 修复：在装配时冻结活动代次；发布新代次后，旧 Web 和 CLI 装配必须拒绝执行，新装配正常消费。补齐对应回归测试。
2. 检查 `git merge-base` 与 `origin/main` 是否有冲突，若有冲突则 `git merge origin/main` 干净解决。
3. 跑通相关 PHPUnit、PHPStan 与 `git diff --check`，用 `git commit -s` 提交。
EOF

fix_one 280 "$B280" "$TASK_DIR/prompt-280.md"
fix_one 259 "$B259" "$TASK_DIR/prompt-259.md"

# 紧接着进行 Sol 独立只读终审并自动合入
rm -rf "$TASK_DIR/repo"
gh repo clone "$REPO" "$TASK_DIR/repo" -- --depth=80 > "$TASK_DIR/sol-clone.log" 2>&1
git -C "$TASK_DIR/repo" fetch origin main >> "$TASK_DIR/sol-clone.log" 2>&1
git -C "$TASK_DIR/repo" fetch origin "pull/280/head:pr-280" >> "$TASK_DIR/sol-clone.log" 2>&1 || true
git -C "$TASK_DIR/repo" fetch origin "pull/259/head:pr-259" >> "$TASK_DIR/sol-clone.log" 2>&1 || true

cat > "$TASK_DIR/sol-prompt.md" <<'EOF'
你现在对 `supdger/sandadmin` 刚由 Astra 修完最后 1 处 P1 的 PR #280 与 PR #259 做最终只读安全复审，并给出可无冲突合入 `origin/main` 的精确顺序。

本地仓库在 `./repo`，分支为 `origin/main`、`pr-280`、`pr-259`。
1. 只读审查，绝不修改 `./repo`。
2. 核对 #280：`DevWriteGuard` 提交期间路径绑定（复核后目录变化时原目录/移走目录/替代目录均无写入），且 `merge-gates.yml` 与 `phpunit.xml.dist` 同时保留了 #279 Contract 与 #280 Dev 两套测试。
3. 核对 #259：`PluginExecutionCatalog` 在装配期冻结代次，原地升级发布新代次后旧 Web/CLI 装配拒绝执行、新装配正常消费。
4. 第一行严格输出 `MERGE_ORDER: 280 259`（或仅列零 P0/P1 且无冲突的编号，或 `MERGE_ORDER: NONE`），随后分 PR 简明写核验结论。
EOF

(cd "$TASK_DIR" && "$CODEX" exec \
  --skip-git-repo-check \
  --model gpt-6.2-sol \
  -c model_reasoning_effort=high \
  --sandbox read-only \
  -o "$TASK_DIR/sol-audit-report.md" \
  - < "$TASK_DIR/sol-prompt.md") > "$TASK_DIR/sol-stdout.log" 2>&1
SOL_EC=$?

ORDER_LINE=$(grep -m1 '^MERGE_ORDER:' "$TASK_DIR/sol-audit-report.md" 2>/dev/null || echo "MERGE_ORDER: NONE")
MERGED=()
FAILED_MERGE=()
SKIPPED=()
ORDER_VAL=$(echo "$ORDER_LINE" | sed 's/^MERGE_ORDER:[[:space:]]*//')
if [ "$SOL_EC" -eq 0 ] && [ "$ORDER_VAL" != "NONE" ] && [ -n "$ORDER_VAL" ]; then
  for num in $ORDER_VAL; do
    if ! [[ "$num" =~ ^[0-9]+$ ]]; then continue; fi
    for _w in $(seq 1 24); do
      if gh pr checks "$num" -R "$REPO" >> "$TASK_DIR/merge.log" 2>&1; then
        break
      fi
      if gh pr checks "$num" -R "$REPO" 2>/dev/null | grep -qiE '\bfail\b'; then
        break
      fi
      sleep 15
    done
    if gh pr checks "$num" -R "$REPO" >> "$TASK_DIR/merge.log" 2>&1; then
      if gh pr merge "$num" -R "$REPO" --squash --delete-branch=false >> "$TASK_DIR/merge.log" 2>&1; then
        MERGED+=("#${num}")
      else
        FAILED_MERGE+=("#${num}(merge_failed)")
      fi
    else
      SKIPPED+=("#${num}(checks_not_green)")
    fi
  done
fi

{
  echo "# Codex 一条龙（Astra 修 + Sol 审合）PR #280/#259 结果（第 94 批）"
  echo ""
  echo "- Astra #280：$(cat "$TASK_DIR/status-280.txt" 2>/dev/null || echo unknown)"
  echo "- Astra #259：$(cat "$TASK_DIR/status-259.txt" 2>/dev/null || echo unknown)"
  echo "- Sol 退出码：${SOL_EC}"
  echo "- Sol 审定顺序：${ORDER_LINE}"
  echo "- 实际合入主干：${MERGED[*]:-无}"
  echo "- 合入失败：${FAILED_MERGE[*]:-无}"
  echo "- 跳过项：${SKIPPED[*]:-无}"
  echo ""
  echo "---"
  echo ""
  cat "$TASK_DIR/sol-audit-report.md" 2>/dev/null || tail -n 50 "$TASK_DIR/sol-stdout.log"
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"

rm -rf "$TASK_DIR/repo"
