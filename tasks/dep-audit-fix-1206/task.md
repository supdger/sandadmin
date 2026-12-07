只用免费 swe-2-1-high（开工先在 ~/agent-work/assistant/models.txt 核对它标为 Free），唯一子代理是本目录 reviewer，不用任何收费模型、ChatGPT CLI 或 Antigravity。

问题：supdger/sandadmin main 的 dependency-audit 又红了（`composer audit --locked` 和 `pnpm audit --audit-level=high` 都失败，目标 commit 3b7303a 之后新披露的漏洞），挡住 https://github.com/supdger/sandadmin/pull/158 、https://github.com/supdger/sandadmin/pull/159 等所有改动单的“检查全绿”。上次同类修复是 PR #150。

要做：从最新 main 开一张 PR，把有修复版本的依赖升到修复版（只动锁文件和必要的版本约束，不改业务代码），跑全套检查和测试；没有修复版本的，按仓库现有忽略清单规矩写明理由和到期复查日期。reviewer 独立审。PR 做到 ready、不合并。不 force push，不用 --no-verify，不建库。

RESULT.md 首段三四句大白话：修了哪些、还剩哪些没修复版本、PR 链接。最后一行输出 `=== RUN COMPLETE ===`。
