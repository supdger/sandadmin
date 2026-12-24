#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
AGY="$HOME/.local/bin/agy"
REPO="supdger/sandadmin"
B251="feat/1x-n01-lifecycle-db-schema-1221"
B270="feat/1x-perf-and-chaos-suite-1221"
TASK_DIR="$(pwd)"

run_neon() {
  local NUM="$1"
  local BRANCH="$2"
  local PROMPT_FILE="$3"
  local MSG="$4"
  local WORK="$TASK_DIR/repo-${NUM}"
  rm -rf "$WORK"
  gh repo clone "$REPO" "$WORK" -- --depth=60 > "$TASK_DIR/clone-${NUM}.log" 2>&1
  git -C "$WORK" fetch origin main "$BRANCH" >> "$TASK_DIR/clone-${NUM}.log" 2>&1
  git -C "$WORK" checkout -B "$BRANCH" "origin/$BRANCH" >> "$TASK_DIR/clone-${NUM}.log" 2>&1

  (cd "$WORK" && "$AGY" \
    --print="$(cat "$PROMPT_FILE")" \
    --model gemini-4-neon-medium \
    --print-timeout 1500s) > "$TASK_DIR/neon-${NUM}.log" 2>&1
  local EC=$?
  local STATUS="failed(ec=${EC})"
  if [ "$EC" -eq 0 ]; then
    if [ -n "$(git -C "$WORK" status --porcelain)" ]; then
      git -C "$WORK" add -A
      git -C "$WORK" -c user.name="supdger" -c user.email="supdger@163.com" commit -s -m "$MSG" >> "$TASK_DIR/push-${NUM}.log" 2>&1 || true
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

cat > "$TASK_DIR/prompt-251.md" <<'EOF'
你在当前目录（PR #251 分支）只需要修复 CI 中唯一的 1 项失败：`Sandadmin\Tests\Unit\Tools\ErrorI18nGateTest::testRepositoryGatePassesWithCurrentBaseline`。
禁止把测试放到后台跑，直接前台运行定向单测；严禁修改 0015-0040 历史迁移，严禁改变 #251 的业务逻辑（卸载恢复与 disabled->enabled 启用逻辑保持不变）。

失败原因是以下 4 个文件新增了硬编码中文接口/异常文案（15 处）：
- `server/plugin/sandadmin/src/Module/Package/DbalPluginRegistry.php`
- `server/plugin/sandadmin/src/Module/Package/MemoryPluginRegistry.php`
- `server/plugin/sandadmin/src/Module/Package/PackageExecutor.php`
- `server/plugin/sandadmin/src/Module/Package/PackageJournal.php`

请先查看 `server/plugin/sandadmin/tests/Unit/Tools/ErrorI18nGateTest.php` 的门禁规则以及这 4 个文件既有错误文案的写法（按仓库规范接入 i18n 文案表或规范错误码/英文内部消息），同步更新对应测试断言（若有断言中文字符串的地方）。
修复后在前台跑通：
1. `ErrorI18nGateTest`
2. `PackageExecutorTest`、`PackageJournalTest`、`LifecycleSchemaN01Test`
3. `git diff --check`
用 `git commit -s` 提交改动。
EOF

cat > "$TASK_DIR/prompt-270.md" <<'EOF'
你在当前目录（PR #270 分支）修复第 85 批 Sol 复审的最后 2 处 P1。禁止使用后台任务，直接前台跑定向测试：
1. `tools/perf/lib/WorkerProcess.php:14–47,125–133` 与 `tools/perf/lib/IsolationGuard.php:187–207`：首个 HTTP 请求前核实目标地址族（IPv4/IPv6）、实际监听 socket、PID 与 Master 归属一致，双栈不同服务或仅标题匹配未监听目标地址的进程必须拒绝；补齐单测。
2. `tools/perf/lib/WhitelistCommand.php:53–63`：核验 Master PID 与指纹后直接绑定该已核验 PID 发送 reload 信号，不再由子命令重新读取可能被替换的 PID 文件；补齐单测。
前台跑通 `tests/Perf` 单元测试与 `git diff --check`，用 `git commit -s` 提交改动。
EOF

run_neon 251 "$B251" "$TASK_DIR/prompt-251.md" "fix(package): satisfy ErrorI18nGateTest for N01 package messages"
run_neon 270 "$B270" "$TASK_DIR/prompt-270.md" "fix(perf): bind HTTP listener socket and verified Master PID on reload"

{
  echo "# Gemini 4 Neon 修复 PR #251（i18n 门禁）与 PR #270 结果（第 96 批）"
  echo ""
  echo "- PR #251：$(cat "$TASK_DIR/status-251.txt" 2>/dev/null || echo unknown)"
  echo "- PR #270：$(cat "$TASK_DIR/status-270.txt" 2>/dev/null || echo unknown)"
  echo ""
  echo "## PR #251 日志尾"
  tail -n 30 "$TASK_DIR/neon-251.log" 2>/dev/null || true
  echo ""
  echo "## PR #270 日志尾"
  tail -n 30 "$TASK_DIR/neon-270.log" 2>/dev/null || true
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
