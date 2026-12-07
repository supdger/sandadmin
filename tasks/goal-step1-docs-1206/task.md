只用免费 swe-2-1-high（开工先在 ~/agent-work/assistant/models.txt 核对它标为 Free），唯一子代理是本目录 reviewer，不用任何收费模型、ChatGPT CLI 或 Antigravity。

目标：收口 1.x 第一步“无库非核心”里剩余的 3 项文档工作（均按老板 2026-11-19 定案：MySQL 最低 8.4 LTS、PostgreSQL 15+、工作流做插件、SandAI 内置不需要 MySQL、许可证统一 MIT）：
1. B17 不支持清单与部署文档。
2. N-o 支持周期与弃用政策文档。
3. N-e AGENTS.md 和文档改写剩余项（补齐 D 节必改 6 中未闭合的插件契约指路、artd 发布配置与 zip 拷贝约定退役标注等，先核对最新 main 已有 PR #98/#151 不重复改）。

规矩：
- 只改文档，不改业务代码，不建库，不碰 #95/#121/#147/#148/#149 路径，不碰 pet_retail 和进销存。
- 每项独立开一张 ready PR（或关联紧密的合一张，但职责清楚），不合并，跑全套快档检查，reviewer 独立审 PASS。
- 涉及待老板/法务定案的（如 CLA/DCO、个人信息合规）不动，只在 RESULT.md 记一句。
- 不 force push，不用 --no-verify，最长 4 小时。

RESULT.md 首段三四句大白话：完成了哪几项、PR 链接、检查和 reviewer 结论。最后一行输出 `=== RUN COMPLETE ===`。
