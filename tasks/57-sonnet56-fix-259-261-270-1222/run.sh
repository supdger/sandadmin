#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
DEVIN="/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin"
TASK_DIR="$(pwd)"

# 1. Detect exact Sonnet 5.6 model ID in Devin CLI (never silently fall back to Opus)
MODELS_OUT="$("$DEVIN" models 2>&1 || true)"
SONNET_MODEL="$(printf '%s\n' "$MODELS_OUT" | grep -oE '[a-zA-Z0-9._-]*sonnet[-_.]?5[-_.]?6[a-zA-Z0-9._-]*' | grep -vi 'fast' | grep -i 'medium' | head -n 1 || true)"
if [ -z "$SONNET_MODEL" ]; then
  SONNET_MODEL="$(printf '%s\n' "$MODELS_OUT" | grep -oE '[a-zA-Z0-9._-]*sonnet[-_.]?5[-_.]?6[a-zA-Z0-9._-]*' | grep -vi 'fast' | head -n 1 || true)"
fi

if [ -z "$SONNET_MODEL" ]; then
  {
    echo "# 本机 Sonnet 5.6 串行收口 PR #259/#261/#270 — 未检测到 Sonnet 5.6 模型"
    echo ""
    echo "本机 Devin CLI 的可用模型列表中暂未找到 Sonnet 5.6，已停止执行（未擅自回退为 Opus 或其他模型）。"
    echo ""
    echo "## devin models 输出"
    echo '```'
    printf '%s\n' "$MODELS_OUT" | head -n 80
    echo '```'
    echo "=== RUN COMPLETE ==="
  } > "$TASK_DIR/RESULT.md"
  exit 0
fi

echo "[$(date)] Detected Sonnet 5.6 model: $SONNET_MODEL"

REPO_DIR="$TASK_DIR/repo"
rm -rf "$REPO_DIR"
git clone https://github.com/supdger/sandadmin.git "$REPO_DIR" > "$TASK_DIR/clone.log" 2>&1
if [ $? -ne 0 ]; then
  {
    echo "# 克隆 supdger/sandadmin 失败"
    tail -n 30 "$TASK_DIR/clone.log"
    echo "=== RUN COMPLETE ==="
  } > "$TASK_DIR/RESULT.md"
  exit 1
fi

run_pr_fix() {
  local pr_num="$1"
  local branch="$2"
  local prompt_file="$3"
  local out_file="$4"
  local log_file="$5"

  echo "[$(date)] === Fixing PR #$pr_num ($branch) with $SONNET_MODEL ==="
  git -C "$REPO_DIR" fetch origin "$branch" >> "$log_file" 2>&1
  git -C "$REPO_DIR" checkout -B "$branch" "origin/$branch" >> "$log_file" 2>&1
  git -C "$REPO_DIR" reset --hard "origin/$branch" >> "$log_file" 2>&1
  git -C "$REPO_DIR" clean -fd >> "$log_file" 2>&1

  (cd "$REPO_DIR" && "$DEVIN" --model "$SONNET_MODEL" --permission-mode dangerous --respect-workspace-trust false -p --prompt-file "$prompt_file") >> "$log_file" 2>&1
  local rc=$?
  local head_sha
  head_sha="$(git -C "$REPO_DIR" rev-parse --short HEAD 2>/dev/null || echo unknown)"
  echo "PR #$pr_num ($branch) rc=$rc head=$head_sha" > "$out_file"
  return $rc
}

cat > "$TASK_DIR/prompt_259.md" <<'EOF'
你在 `supdger/sandadmin` 仓库的 `feat/1x-n08-plugin-execution-runtime-stream-1221` 分支（PR #259）。请先读仓库根 `AGENTS.md`。
硬要求：
- 直接在当前分支追加带 DCO（`git commit -s`）提交并推送到 `origin feat/1x-n08-plugin-execution-runtime-stream-1221`，严禁新开 PR、严禁 force-push。
- 严禁调用 Docker Desktop 桌面端或裸 `nohup mysqld`，优先纯终端和已有测试环境。
- 逐项闭环 GPT Sol 第 51 轮对 PR #259 的全部 3 处 P1（路径相对于 `server/plugin/sandadmin/`）：
  1. 可信 SSE 仍未进入正式链路：`openPlugin()` 从认证上下文取会话的链路接入正式 HTTP/SSE 入口（而非仅在单测调用）；补齐存量升级后的活动代次首次发布/初始化入口，避免迁移初值为空导致合法开流被拒（`src/Application/Stream/StreamSupervisor.php:127-184`、`database/migrations/0045_create_plugin_runtime_state.sql:4-13`、`src/Application/Plugin/PluginStateWriter.php:131-139`）。
  2. 正式任务认领仍缺插件归属：默认工厂装配真实插件归属校验器，不得回退为 `noop`；认领过滤在绑定缺失或插件已停用时严格 fail-closed，并用真实默认装配跑通双库回归（`src/Task/TaskRuntime.php:103-106,167-172`、`src/Task/TaskHandlerCatalog.php:24-28`、`src/Task/PdoTaskStore.php:228-232,261-271`）。
  3. 全局审计权限码未在权限树登记导致普通角色无法正式获授：在权威权限树/菜单权限中正式登记该权限码，使 `RoleService` 正常校验并授予普通角色，测试改走正常角色授权流程并覆盖未授权负例（`src/Application/Plugin/HostAuditQueryService.php:37-52`、`src/Module/Org/RoleService.php:411-418,510-540`、`tests/Unit/Application/Plugin/PluginSdkTest.php:188-191`）。
- 跑通 `bash tools/pre-merge.sh --fast` 与相关测试，确认推送成功。
EOF

cat > "$TASK_DIR/prompt_261.md" <<'EOF'
你在 `supdger/sandadmin` 仓库的 `feat/1x-n12-production-stability-runtime-closeout-1221` 分支（PR #261）。请先读仓库根 `AGENTS.md`。
硬要求：
- 直接在当前分支追加带 DCO（`git commit -s`）提交并推送到 `origin feat/1x-n12-production-stability-runtime-closeout-1221`，严禁新开 PR、严禁 force-push。
- 严禁调用 Docker Desktop 桌面端或裸 `nohup mysqld`，优先纯终端和已有测试环境。
- 逐项闭环 GPT Sol 第 51 轮对 PR #261 的全部 3 处 P1：
  1. 只读部署路径分裂：统一 `server/plugin/sandadmin/bin/id-node.php:13-28` 与 `server/config/database.php:10-31` 的外置配置加载路径（仅用外置配置时也能加载完整数据库参数）；`ReadOnlyDeploymentTest.php:49-81,95-137` 改为从只读源码执行正式安装后再启动，不得直接写 `.env` 和 `install.lock` 绕过安装。
  2. 持锁连接断开后旧安装者仍可继续写入：解决 `SetupCoordinator.php:126-142` 与 `SetupService.php:349-356,378-405` 中外层锁连接与内层迁移/建管理员/写完成标记连接分裂的问题，确保持锁断开后旧安装者立即中止且不能再写入完成标记，补并发断连负例测试。
  3. 副本配置与事务失败收尾阻断：显式配置 `DB_READ_*` 时副本不得错误继承冲突的主库 `DB_URL`（`server/config/database.php:73-75,107-131`）；原生回滚遇非连接型异常时彻底释放/销毁受污染物理会话并准确计入清理失败计数（`ConnectionRegistry.php:414-429,507-513`、`ProcessDatabase.php:306-335,379-385`）。
- 跑通 `bash tools/pre-merge.sh --fast` 与相关测试，确认推送成功。
EOF

cat > "$TASK_DIR/prompt_270.md" <<'EOF'
你在 `supdger/sandadmin` 仓库的 `feat/1x-perf-and-chaos-suite-1221` 分支（PR #270）。请先读仓库根 `AGENTS.md`。
硬要求：
- 直接在当前分支追加带 DCO（`git commit -s`）提交并推送到 `origin feat/1x-perf-and-chaos-suite-1221`，严禁新开 PR、严禁 force-push。
- 严禁调用 Docker Desktop 桌面端或裸 `nohup mysqld`，优先纯终端和已有测试环境。
- 逐项闭环 GPT Sol 第 51 轮对 PR #270 的全部 2 处 P1：
  1. 隔离目标仍可能错指：修复双栈夹具中仅 IPv4 属于目标容器时 `localhost` 仍通过归属检查的漏洞；确保故障注入时重新取得的 Worker 快照严格绑定开场核验的 master（`tools/perf/lib/IsolationGuard.php:179-192,380-402,450-467`、`tools/perf/chaos-orchestrator.php:367-372`）。
  2. 中断和报告未闭环：修复屏蔽窗口内到达的信号在重新开启异步处理后仍滞留队列的问题（`tools/perf/lib/LoadRunner.php:79-115`）；修复报告复算中数据库连续恢复次数为 0、Redis 未观测到降级、Worker 缺新 PID 且状态不一致仍判 PASS 的问题（`tools/perf/lib/ReportGenerator.php:122-123,444-479`），补齐严格负例测试。
- 跑通 `bash tools/pre-merge.sh --fast` 与相关测试，确认推送成功。
EOF

run_pr_fix 259 "feat/1x-n08-plugin-execution-runtime-stream-1221" "$TASK_DIR/prompt_259.md" "$TASK_DIR/res_259.txt" "$TASK_DIR/log_259.txt"
RC259=$?
run_pr_fix 261 "feat/1x-n12-production-stability-runtime-closeout-1221" "$TASK_DIR/prompt_261.md" "$TASK_DIR/res_261.txt" "$TASK_DIR/log_261.txt"
RC261=$?
run_pr_fix 270 "feat/1x-perf-and-chaos-suite-1221" "$TASK_DIR/prompt_270.md" "$TASK_DIR/res_270.txt" "$TASK_DIR/log_270.txt"
RC270=$?

# Auto-cleanup temporary repo copy after completion
rm -rf "$REPO_DIR"

{
  echo "# 本机 Sonnet 5.6 串行收口 PR #259/#261/#270 结果"
  echo ""
  echo "- 使用模型：\`$SONNET_MODEL\`"
  echo "- PR #259：$(cat "$TASK_DIR/res_259.txt" 2>/dev/null || echo rc=$RC259)"
  echo "- PR #261：$(cat "$TASK_DIR/res_261.txt" 2>/dev/null || echo rc=$RC261)"
  echo "- PR #270：$(cat "$TASK_DIR/res_270.txt" 2>/dev/null || echo rc=$RC270)"
  echo "- 临时代码副本：已自动回收删除"
  echo ""
  echo "## PR #259 尾部日志"
  tail -n 30 "$TASK_DIR/log_259.txt" 2>/dev/null || true
  echo ""
  echo "## PR #261 尾部日志"
  tail -n 30 "$TASK_DIR/log_261.txt" 2>/dev/null || true
  echo ""
  echo "## PR #270 尾部日志"
  tail -n 30 "$TASK_DIR/log_270.txt" 2>/dev/null || true
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
