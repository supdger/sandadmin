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
    --full-auto \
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

cat > "$TASK_DIR/prompt-279.md" <<'EOF'
你现在在当前目录（PR #279 分支 `feat/1x-mcp-p0-shared-contract-and-validator-1223`）彻底修复第 83 批 Sol 复审指出的最后 2 处 P1：

1. **冷启动防旧签名快照回滚**：
   - 定位：`server/app/Mcp/Contract/SignedContractHistory.php:31–75`、`server/app/Mcp/Contract/ContractRegistry.php:98–120`。
   - 修复：引入独立可信的最新检查点契约（如构造注入 `TrustedHistoryCheckpointInterface` / 固定签名检查点），冷启动时校验快照根摘要与序列号必须与独立可信检查点一致；拒绝完整旧快照和发布前的旧空快照，仅接受与独立可信检查点一致的最新快照。补齐对应单元测试。

2. **签名历史逐版全量校验**：
   - 定位：`server/app/Mcp/Contract/SignedContractHistory.php:172–214`、`server/app/Mcp/Contract/ContractRegistry.php:124–136`。
   - 修复：冷启动加载历史时，逐份解析并校验原始 JSON 蓝图，并逐对校验所有相邻版本演进（确保中间版本也不能替换字段 ID、清除墓碑或降级 `secret_never`）。用有效签名构造上述三类非法历史演进用例并断言严格拒绝。

3. 保持既有 63 字节标识符、数值溢出、`secret_never` 单调锁及 PHPUnit/CI 收录不变；跑通 `tests/Unit/Mcp/Contract`、`phpstan` 与 `git diff --check`。提交用 `git commit -s`。
EOF

cat > "$TASK_DIR/prompt-280.md" <<'EOF'
你现在在当前目录（PR #280 分支 `feat/1x-mcp-p0-dev-stdio-and-agent-kit-1223`）彻底修复第 83 批 Sol 复审指出的最后 3 处 P1，并注意与 `#279` 合并时不丢双方配置：

1. **消除复核与落盘之间的 TOCTOU 竞态**：
   - 定位：`server/app/Mcp/Dev/DevWriteGuard.php:269–343`。
   - 修复：新建目标严格使用原子独占创建（`O_CREAT|O_EXCL` / `fopen(..., 'xb')` 或硬链接，绝不在失败后回退到覆盖式 `rename()`）；更新已有目标在锁内使用目录身份句柄/文件锁与二次身份断言约束最终写入，确保复核后人工保存、删除或父目录被替换时绝不覆盖、绝不重建、绝不越界。补齐确定性回归测试覆盖上述三种竞态。

2. **锁内迁移扫描禁用 `glob()` 改用字面目录枚举**：
   - 定位：`server/app/Mcp/Dev/DevWriteGuard.php:384–395`。
   - 修复：用 `scandir()` / `opendir()` 按字面路径枚举目录，读取失败立即 fail-closed 拒写（绝不当作空目录）。补充带方括号（如 `[test]`）的仓库路径回归测试，确认同目录同四位版本号不同名升级文件只能写入一份。

3. **堵住最后两个凭据输出路径**：
   - 定位：`server/app/Mcp/Dev/ProjectInspector.php:54–89`、`server/app/Mcp/Dev/ResourceRegistry.php:53–78`。
   - 修复：`ProjectInspector` 对 `DB_TYPE` 只返回固定白名单枚举（如 `pgsql`/`mysql`/`unknown`），绝不原样回显未知值或变量展开结果；`ResourceRegistry` 逐段拒绝符号链接、越界路径及读取前后文件身份变化。用假凭据补充回归测试，断言正常响应和错误消息均无泄漏。

4. 跑通 `tests/Unit/Mcp/Dev`、`phpstan` 与 `git diff --check`。提交用 `git commit -s`。
EOF

run_one 279 "$B279" "$TASK_DIR/prompt-279.md"
run_one 280 "$B280" "$TASK_DIR/prompt-280.md"

{
  echo "# Astra 定点收口 MCP P0 (#279/#280) 结果（第 88 批）"
  echo ""
  echo "- PR #279：$(cat "$TASK_DIR/status-279.txt" 2>/dev/null || echo unknown)"
  echo "- PR #280：$(cat "$TASK_DIR/status-280.txt" 2>/dev/null || echo unknown)"
  echo ""
  echo "## PR #279 汇报"
  cat "$TASK_DIR/astra-279.md" 2>/dev/null || tail -n 40 "$TASK_DIR/astra-279.log"
  echo ""
  echo "## PR #280 汇报"
  cat "$TASK_DIR/astra-280.md" 2>/dev/null || tail -n 40 "$TASK_DIR/astra-280.log"
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
