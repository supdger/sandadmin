【任务】把第 118 号未合并单接到当前主线并解开冲突（只更新这张单，不合入）

模型必须用 swe-2-1-high（写在同目录 model.txt）。你是执行者，不是合并者。

一、目标

把已开出的未合并单 https://github.com/supdger/sandadmin/pull/118 接到当前 origin/main（已含第 132 号单，主线头在开工时至少应包含合并提交 1cd67b2a478c426346f1ac4bc55e5c5b32435717），解开冲突，保持这张单 OPEN、未合并，交给技术总监独立验收。

- 现有分支：`feat/observability-base`
- 现有 head：`3fbee6ff58296f662557ce887fc229d0973976ae`
- 标题：feat(server): 可观测基础 M-18a——结构化日志、request_id 统一与任务串联、告警与错误预算契约
- 开工前核对：相对 main 约落后 40 个提交、超前 3 个提交，GitHub 显示 CONFLICTING/DIRTY。必须把当前 main 合进本分支并推送，不能跳过。

二、做法

1. 从 origin 更新。在 `feat/observability-base` 上执行 `git merge origin/main`（不要 rebase、不要强推、不要 reset --hard、不要 --no-verify）。
2. 若有冲突：只做解开冲突，保留两边已有意图；不要借机加新功能，不要把今天的正式规则改进现有代码。
3. 不要新开一张重复单。更新并推送现有分支，让第 118 号单自动跟上。普通 push，不要 force push。
4. 若远端已有别人刚把第 118 号单接到含第 132 号单的主线并推送，不要重复开单，把现有单 URL、state、分支、SHA 和验证结果写入 RESULT 后结束。
5. 能在不启本机隔离测试库的前提下，跑本地 `vendor/bin/phpunit --testsuite unit`、`vendor/bin/phpstan analyse`、`tools/pre-merge.sh --fast`（或仓库同等快档），把结果写入 RESULT。不要为了跑集成或慢档去启隔离库。
6. 推送后不要合并，不要关闭这张单，不要发布、不要出生产包、不要部署。

三、禁止

- 不要合入第 118 号单或任何其他单，不要发布，不要出生产包，不要启本机隔离测试库，不要建库。
- 不要做 12k，不要做第 128 号后续，不要另造新项。另有并行作业 `12k-graceful-drain-1128` 和 `rebase-pr113-main-1128` 仍在跑，不要改它们的分支或工作树（`feat/graceful-drain`、`feat/graceful-drain-1128`、`feat/route-permission-gate`）。也不要改已完成的 `feat/outbound-http`（第 117 号单）。
- 不要把今天的正式规则改进现有代码；本任务只接到主线并解冲突。
- 不要改 mysql-8.4、e2e 已登记的允许失败，不要把检查写成“主线慢档已经全部绿”，也不要把未核完的主线检查写成全部通过。
- 不要打断其他正在跑的作业。

四、交付

RESULT.md 写清：开工时 origin/main 的 SHA（必须含第 132 号单的合并提交）、是否发生冲突、冲突怎么解的、本地检查结果、第 118 号单仍 OPEN 未合并的完整 URL、更新后的分支头 SHA，并写明未合入、未发布、未启隔离库。不要把主线慢档写成已经全部绿。

任务目录是 ~/agent-work/assistant/rebase-pr118-main-1128/，RESULT.md 必须写在这里。

最后一行输出：
=== RUN COMPLETE ===
