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
    echo "# 本机 Sonnet 5.6 串行收口根部 PR #251/#268/#276/#258 — 未检测到 Sonnet 5.6 模型"
    echo ""
    echo "本机 Devin CLI 未检测到 Sonnet 5.6，已停止执行（未擅自回退为 Opus）。"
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

cat > "$TASK_DIR/prompt_251.md" <<'EOF'
你在 `supdger/sandadmin` 仓库的 `feat/1x-n01-lifecycle-db-schema-1221` 分支（PR #251）。请先读仓库根 `AGENTS.md`。
硬要求：
- 直接在当前分支追加带 DCO（`git commit -s`）提交并推送到 `origin feat/1x-n01-lifecycle-db-schema-1221`，严禁新开 PR、严禁 force-push。
- 严禁调用 Docker Desktop 桌面端或裸 `nohup mysqld`，优先纯终端和已有测试环境。
- 严格不动 0015–0040 共 104 份冻结历史 SQL。
- 逐项闭环 Sol 第 60 轮对 PR #251 仅剩的 2 处 P1：
  1. 卸载恢复方向可能丢失：`PackageExecutor.php:105–152` 在契约收集前写入 `unregistered`，失败后先恢复目录和账本再尝试撤销标记；若目录已恢复、账本仍是 `uninstalled` 时进程中断，`PackageJournal.php:122–159,174–177` 下次恢复会按卸载完成结案，且 `PackageExecutor.php:167–219` 在日志仍待恢复时可能返回成功。改为：在首次恢复动作前持久化回滚方向，契约收集通过后才持久化卸载提交决定并清理备份；未结案时 CLI 返回失败，结案后目录、`state` 和 `desired_state` 一致；补齐标记写入失败、目录恢复后进程退出、重复恢复单测。
  2. 有历史插件的库降不到 `0040`：双库 `backfill/legacy_plugin_state_to_enabled.sql:9–15` 只在升级时转换状态，`0041_drop_plugin_state_check.down.sql:5–6` 恢复的旧 CHECK 会拒绝 `enabled`。改为：对可逆记录做有依据的逆向转换，对旧结构无法表示的状态在任何回退步骤前明确拒绝；补齐有历史插件数据时 `0040 -> 0104 -> 0040 -> 0104` 验证用例。
- 跑通 `bash tools/pre-merge.sh --fast` 与相关测试，确认推送成功。
EOF

cat > "$TASK_DIR/prompt_268.md" <<'EOF'
你在 `supdger/sandadmin` 仓库的 `feat/1x-s07-host-frontend-ai-cleanup-and-generic-workbench-1221` 分支（PR #268）。请先读仓库根 `AGENTS.md`。
硬要求：
- 直接在当前分支追加带 DCO（`git commit -s`）提交并推送到 `origin feat/1x-s07-host-frontend-ai-cleanup-and-generic-workbench-1221`，严禁新开 PR、严禁 force-push。
- 严禁调用 Docker Desktop 桌面端或裸 `nohup mysqld`，优先纯终端和已有测试环境。
- 彻底闭环 Sol 第 61 轮对 PR #268 仅剩的 1 处 P1：
  - `server/plugin/sandadmin/src/Module/Org/RoleService.php:377–388` 自动保留所有权限树外的存量权限码，导致 `Contract/Generated/PermissionRegistry.php:37,76` 定义的有效宿主权限（如 `system:file:cleanup`）无法通过角色保存撤销。
  - 修复：自动保留集合必须排除 `PermissionRegistry::CODES` 中的当前宿主权限（同时保留合法历史插件权限）；补齐回归测试验证：已持有 `system:file:cleanup` 的角色保存空清单后，旧会话失效且重登不再获得该码，同时合法的历史插件授权仍可保留。
- 跑通 `bash tools/pre-merge.sh --fast` 与相关测试，确认推送成功。
EOF

cat > "$TASK_DIR/prompt_276.md" <<'EOF'
你在 `supdger/sandadmin` 仓库的 `feat/1x-n10-host-backend-sandai-strip-1222` 分支（PR #276）。请先读仓库根 `AGENTS.md`。
硬要求：
- 直接在当前分支追加带 DCO（`git commit -s`）提交并推送到 `origin feat/1x-n10-host-backend-sandai-strip-1222`，严禁新开 PR、严禁 force-push。
- 严禁调用 Docker Desktop 桌面端或裸 `nohup mysqld`，优先纯终端和已有测试环境。
- 严格保持 `0015–0040` 共 104 份历史 SQL 与 `origin/main` 逐字节一致。
- 彻底闭环 Sol 第 61 轮对 PR #276 仅剩的 1 处 P1：
  - `Infra/Migration/MigrationRunner.php:502–503` 跳过退役版本，但 `Infra/Migration/LedgerConsistency.php:74–85` 仍按完整目录检查连续性，导致接入 `0041+` 后 `Infra/Health/ReadinessChecker.php:181` 会把合法的新装/`0014` 库判为未就绪，且恢复计划 `MigrationRunner.php:1333–1343` 仍会插入退役版本。
  - 修复：让迁移执行、账本连续性校验、就绪检查和恢复计划重建共用同一套退役版本跳过规则，同时保留已有历史账本的 checksum 校验；补齐双库回归测试覆盖空库、`0014`、部分历史区间及完整 `0040` 库升级到 `0041/0042` 后的再次升级、就绪检查、允许范围内回退和中断恢复。
  - 同时如存在仍访问已删 AI 页面的宿主 E2E 用例（见 `admin-web/e2e/sandai-fixture.ts:327–328`），一并核查清理。
- 跑通 `bash tools/pre-merge.sh --fast` 与相关测试，确认推送成功。
EOF

cat > "$TASK_DIR/prompt_258.md" <<'EOF'
你在 `supdger/sandadmin` 仓库的 `feat/1x-n05-contract-build-immutable-assembly-1221` 分支（PR #258）。请先读仓库根 `AGENTS.md`。
硬要求：
- 直接在当前分支追加带 DCO（`git commit -s`）提交并推送到 `origin feat/1x-n05-contract-build-immutable-assembly-1221`，严禁新开 PR、严禁 force-push。
- 严禁调用 Docker Desktop 桌面端或裸 `nohup mysqld`，优先纯终端和已有测试环境。
- 彻底闭环 Sol 第 61 轮对 PR #258 仅剩的 1 处 P1：
  - `Bootstrap/ExecutionAssemblyGuard.php:24` 与 `Bootstrap/ContractIntegrityGuard.php:48–64` 强制读取默认的 `assembly/current.json`，但 `tools/build-release.sh:55,69` 打出 `compiled` 编译包时未生成、签署并原子激活不可变装配，导致正式编译包启动即退出。
  - 修复：在 `tools/build-release.sh` 完成源码剔除和配置落位后，生成已签名的不可变装配并原子激活 `assembly/current.json`；补齐端到端验证用例，用正式 `tools/build-release.sh` 产出的制品验证装配守卫与就绪检查读取同一装配代次，重启后仍可正常挂载。
- 跑通 `bash tools/pre-merge.sh --fast` 与相关测试，确认推送成功。
EOF

run_pr_fix 251 "feat/1x-n01-lifecycle-db-schema-1221" "$TASK_DIR/prompt_251.md" "$TASK_DIR/res_251.txt" "$TASK_DIR/log_251.txt"
RC251=$?
run_pr_fix 268 "feat/1x-s07-host-frontend-ai-cleanup-and-generic-workbench-1221" "$TASK_DIR/prompt_268.md" "$TASK_DIR/res_268.txt" "$TASK_DIR/log_268.txt"
RC268=$?
run_pr_fix 276 "feat/1x-n10-host-backend-sandai-strip-1222" "$TASK_DIR/prompt_276.md" "$TASK_DIR/res_276.txt" "$TASK_DIR/log_276.txt"
RC276=$?
run_pr_fix 258 "feat/1x-n05-contract-build-immutable-assembly-1221" "$TASK_DIR/prompt_258.md" "$TASK_DIR/res_258.txt" "$TASK_DIR/log_258.txt"
RC258=$?

# Auto-cleanup temporary repo copy after completion
rm -rf "$REPO_DIR"

{
  echo "# 本机 Sonnet 5.6 串行收口根部 PR #251/#268/#276/#258 结果"
  echo ""
  echo "- 使用模型：\`$SONNET_MODEL\`"
  echo "- PR #251：$(cat "$TASK_DIR/res_251.txt" 2>/dev/null || echo rc=$RC251)"
  echo "- PR #268：$(cat "$TASK_DIR/res_268.txt" 2>/dev/null || echo rc=$RC268)"
  echo "- PR #276：$(cat "$TASK_DIR/res_276.txt" 2>/dev/null || echo rc=$RC276)"
  echo "- PR #258：$(cat "$TASK_DIR/res_258.txt" 2>/dev/null || echo rc=$RC258)"
  echo "- 临时代码副本：已自动回收删除"
  echo ""
  echo "## PR #251 尾部日志"
  tail -n 25 "$TASK_DIR/log_251.txt" 2>/dev/null || true
  echo ""
  echo "## PR #268 尾部日志"
  tail -n 25 "$TASK_DIR/log_268.txt" 2>/dev/null || true
  echo ""
  echo "## PR #276 尾部日志"
  tail -n 25 "$TASK_DIR/log_276.txt" 2>/dev/null || true
  echo ""
  echo "## PR #258 尾部日志"
  tail -n 25 "$TASK_DIR/log_258.txt" 2>/dev/null || true
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
