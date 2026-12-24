#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
REPO="supdger/sandadmin"
B279="feat/1x-mcp-p0-shared-contract-and-validator-1223"
B280="feat/1x-mcp-p0-dev-stdio-and-agent-kit-1223"
TASK_DIR="$(pwd)"

run_one() {
  local NUM="$1"
  local BRANCH="$2"
  local PROMPT_FILE="$3"
  local WORK="$TASK_DIR/repo-${NUM}"
  rm -rf "$WORK"
  gh repo clone "$REPO" "$WORK" -- --depth=50 > "$TASK_DIR/clone-${NUM}.log" 2>&1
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
      git -C "$WORK" -c user.name="supdger" -c user.email="supdger@163.com" commit -s -m "fix(mcp): close final Sol P1 findings on PR #${NUM}" >> "$TASK_DIR/push-${NUM}.log" 2>&1 || true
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

cp "$TASK_DIR/../88-astra-fix-279-280-1223/run.sh" /dev/null 2>/dev/null || true

cat > "$TASK_DIR/prompt-279.md" <<'EOF'
你现在在当前目录（PR #279 分支 `feat/1x-mcp-p0-shared-contract-and-validator-1223`）彻底修复第 83 批 Sol 复审指出的最后 2 处 P1：

1. **冷启动防旧签名快照回滚**：`SignedContractHistory.php:31–75`、`ContractRegistry.php:98–120` 引入独立可信的最新检查点契约（如 `TrustedHistoryCheckpointInterface`），冷启动校验快照根摘要与序列号必须与独立可信检查点一致；拒绝完整旧快照和发布前旧空快照，仅接受与独立可信检查点一致的最新快照，补齐单测。
2. **签名历史逐版全量校验**：`SignedContractHistory.php:172–214`、`ContractRegistry.php:124–136` 冷启动逐份校验原始 JSON 并逐对校验所有相邻版本演进，用有效签名覆盖“中间版本换字段 ID / 清墓碑 / 降级 secret_never”三类非法演进的拒绝回归。
3. 跑通可用 PHPUnit/PHPStan 与 `git diff --check`，用 `git commit -s` 提交。
EOF

cat > "$TASK_DIR/prompt-280.md" <<'EOF'
你现在在当前目录（PR #280 分支 `feat/1x-mcp-p0-dev-stdio-and-agent-kit-1223`）彻底修复第 83 批 Sol 复审指出的最后 3 处 P1：

1. **消除复核与落盘之间的 TOCTOU 竞态**：`DevWriteGuard.php:269–343` 新建目标严格独占原子创建（绝不回退覆盖式 `rename()`），更新已有目标受锁内目录身份句柄与目标状态双重约束，补齐复核后人工保存、删除、父目录替换三类确定性回归测试。
2. **锁内迁移扫描禁用 `glob()` 改用字面目录枚举**：`DevWriteGuard.php:384–395` 改用 `scandir()`/`opendir()`，失败即 fail-closed 拒写，补充带方括号仓库路径回归测试确认同号不同名升级文件只写一份。
3. **堵住最后两个凭据输出路径**：`ProjectInspector.php:54–89` 对 `DB_TYPE` 只返回固定白名单枚举；`ResourceRegistry.php:53–78` 拒绝符号链接、越界与读取期间身份变化，用假凭据断言响应与错误零泄漏。
4. 跑通可用 PHPUnit/PHPStan 与 `git diff --check`，用 `git commit -s` 提交。
EOF

run_one 279 "$B279" "$TASK_DIR/prompt-279.md"
run_one 280 "$B280" "$TASK_DIR/prompt-280.md"

{
  echo "# Astra 定点收口 MCP P0 (#279/#280) 结果（第 90 批）"
  echo ""
  echo "- PR #279：$(cat "$TASK_DIR/status-279.txt" 2>/dev/null || echo unknown)"
  echo "- PR #280：$(cat "$TASK_DIR/status-280.txt" 2>/dev/null || echo unknown)"
  echo ""
  cat "$TASK_DIR/astra-279.md" 2>/dev/null || tail -n 30 "$TASK_DIR/astra-279.log"
  echo ""
  cat "$TASK_DIR/astra-280.md" 2>/dev/null || tail -n 30 "$TASK_DIR/astra-280.log"
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
