# 目标任务：线路 6：部门版本、消息分页与整批契约（6 人天）（纯免费 SWE 大块整包）

先完整读取本机 Sol 打包定稿契约：
`/Users/supdger/agent-work/assistant/sol-step2-remaining-contract-1207/step2-remaining-contract.md`

核对 `~/agent-work/assistant/models.txt` 确认 `swe-2-1-high` 为 Free。本任务全程只用免费 `swe-2-1-high` 和本目录 `reviewer`，严禁调用任何收费模型、ChatGPT CLI 或 Antigravity。

## 目标与交付（基于最新 `origin/main` 开 1 张 ready PR，不合并）
1. 严格按照 `step2-remaining-contract.md` 中 **线路 6：部门版本、消息分页与整批契约（6 人天）** 对应的完整文件落点、接口契约、边界约束与必测清单一次性整包施工（A17 部门编辑 version 乐观锁、A18 消息中心游标分页统一组件、整批 .env.example 与 OpenAPI/契约产物收口）。
2. 如线路 1（PR #173）或前面线路（#167–#174）尚未合入 main，按契约做最小解耦接口，严禁越界复制或修改其他线路独占文件，并在 PR 说明中注明与前置 PR 的接续点。
3. 跑完本地 `tools/pre-merge.sh --fast`（如本机 PHP CLI 默认 128M 内存不足，可用仓库外临时 PHPRC 调高 memory_limit，不改仓库配置）及本线路全部新增单测/静态检查。
4. 推送分支并开 ready PR，等待并确认 GitHub Actions 检查（含 phpunit、phpstan、security-regression、dependency-audit、PG15/PG17/MySQL8.4 集成）全绿。
5. 调用本目录 `reviewer` 逐条对照契约独立审查，有 REJECT 就返工直到 PASS。**不合并 PR**。

## 结果要求
- 在 `RESULT.md` 首段用大白话写清 PR 链接、本线路覆盖项、测试与 CI 结果、`reviewer` 结论，以及待整批 Sol 复核的关键点。
- 末行单独输出 `=== RUN COMPLETE ===`。
