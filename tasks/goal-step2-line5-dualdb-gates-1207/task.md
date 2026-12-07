# 目标任务：线路 5：双库、迁移内容和在线预检门禁（5 人天）（纯免费 SWE 大块整包）

先完整读取本机 Sol 打包定稿契约：
`/Users/supdger/agent-work/assistant/sol-step2-remaining-contract-1207/step2-remaining-contract.md`

核对 `~/agent-work/assistant/models.txt` 确认 `swe-2-1-high` 为 Free。本任务全程只用免费 `swe-2-1-high` 和本目录 `reviewer`，严禁调用任何收费模型、ChatGPT CLI 或 Antigravity。

## 目标与交付（基于最新 `origin/main` 开 1 张 ready PR，不合并）
1. 严格按照 `step2-remaining-contract.md` 中 **线路 5：双库、迁移内容和在线预检门禁（5 人天）** 对应的完整文件落点、接口契约、边界约束与必测清单一次性整包施工（N-l/AC-10/A21 双库方言 SQL 门禁、外键同型静态检查、滚动升级 Expand-Contract 规则与大表在线预检门禁）。
2. 注意遵守契约中的共享文件边界，不越界改动其他线路独占文件，不重复修改 PR #167/#168/#169/#170 已有独占文件（如因未合入前置接口需要，可定义最小解耦接口并在 PR 中注明）。
3. 跑完本地 `tools/pre-merge.sh --fast`（如本机 PHP CLI 默认 128M 内存不足，可用仓库外临时 PHPRC 调高 memory_limit，不改仓库配置）及本线路全部新增单测/静态检查。
4. 推送分支并开 ready PR，等待并确认 GitHub Actions 检查（含 phpunit、phpstan、security-regression、dependency-audit、PG15/PG17/MySQL8.4 集成）全绿。
5. 调用本目录 `reviewer` 逐条对照契约独立审查，有 REJECT 就返工直到 PASS。**不合并 PR**。

## 结果要求
- 在 `RESULT.md` 首段用大白话写清 PR 链接、本线路覆盖项、测试与 CI 结果、`reviewer` 结论，以及待整批 Sol 复核的关键点。
- 末行单独输出 `=== RUN COMPLETE ===`。
