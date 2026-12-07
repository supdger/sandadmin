# 目标任务：按 Neon 审计打回意见整改 PR #165（接口错误文案语言包与硬编码门禁，纯免费 SWE）

先读取本机已生成的 Neon 审计报告：
`/Users/supdger/agent-work/assistant/audit-step1-neon-step2-sol-1207/step1-neon-audit.md`

核对 `~/agent-work/assistant/models.txt` 确认 `swe-2-1-high` 为 Free。本任务全程只用免费 `swe-2-1-high` 和本目录 `reviewer`，严禁调用任何收费模型、ChatGPT CLI 或 Antigravity。

## 目标与交付（直接更新现有 PR #165，不合并）
1. 切到 PR #165 的分支 `feat/backend-error-i18n-1206`，先合并最新 `origin/main`（#162 依赖安全修复已合入，合并后 dependency-audit 应恢复绿灯），禁止 force push。
2. 逐条修复 Neon 审计指出的全部 REJECT 问题：
   - 封堵字符串拼接与 Unicode 转义绕过硬编码门禁的路径；
   - 确保开发期门禁脚本/基线文件不会进入生产发布包（核对 `tools/build-release.sh --self-check`）；
   - 修复未声明传递依赖、`Domain -> Application` 分层倒挂、locale 加载缺陷以及脆性 baseline/gate 设计；
   - 如能不触碰 CODEOWNERS 保护路径（如 `server/phpstan.neon.dist`、`tools/`）则尽量撤回对这些路径的修改；若确有必要改动，在 PR 说明和 RESULT.md 中明确单列理由供老板真人审批。
3. 补齐对应单测，跑 `tools/pre-merge.sh --fast`、`php tools/contract-build --check`、`bash tools/build-release.sh --self-check` 等全部相关检查。
4. 调用本目录 `reviewer` 逐条对照 Neon 意见独立复审，直到 PASS。
5. 推送到原分支更新 PR #165，**不合并**。

## 结果要求
- 在 `RESULT.md` 首段用大白话说明 PR #165 每项 Neon 打回点如何修好、是否仍触碰 CODEOWNERS 路径、检查与 `reviewer` 结论。
- 末行单独输出 `=== RUN COMPLETE ===`。
