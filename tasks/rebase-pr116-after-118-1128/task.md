【任务】把第 116 号未合并单再接到已含第 118 号的当前主线（只更新这张单，不合入）

模型必须用 swe-2-1-high（写在同目录 model.txt）。你是执行者，不是合并者。

一、目标

上一轮作业 rebase-pr116-main-1128 已把 https://github.com/supdger/sandadmin/pull/116 接到旧主线 `ec6bb8798b153ebe09b07641d08dc2551b31db16`（含第 117 号）。这还不够。第 118 号单已于 2026-11-28 12:15:32 PT 合入，当前 origin/main 头是 `80cc850aa3acb06a267cd460dbce8cc7f9bbe883`（parents 为 `ec6bb87` 与 `d7b3844`）。必须再把当前 main 合进第 116 号分支，使 `80cc850` 成为祖先。不要只停在 `ec6bb87` 就交差。若 fetch 后 origin/main 又前进，以当时最新 main 为准，但仍必须包含 `80cc850` 这个祖先。

- 现有分支：`feat/package-reject-migrations`
- 现有 head：`91cf4542e7444f771315cb5a9b6aed3285fea45b`（merge 提交，parents 为旧 head `00c772dc5aac144219a793990f5bb725270e3a08` 与 `ec6bb87`）
- 标题：feat(package): M-22 拒收带 migrations 的插件包
- 相对当前 main（80cc850）开工时为 diverged，ahead 2 behind 5。落后的正是第 118 号相关提交。必须把当前 main 合进本分支并推送，不能跳过。
- 不要新开一张重复单。不要复用旧作业目录 rebase-pr116-main-1128。

二、做法

1. 从 origin 更新。在 `feat/package-reject-migrations` 上执行 `git merge origin/main`（不要 rebase、不要强推、不要 reset --hard、不要 --no-verify）。
2. 若有冲突：只做解开冲突，保留两边已有意图；不要借机加新功能，不要把今天的正式规则改进现有代码。上一轮已解过相对 `ec6bb87` 的冲突（`tools/package-ops` 保留主线 PackageText 与本单 error_code，其余契约生成物用合并后的 contract/openapi.yaml 跑 php tools/contract-build 重生）；这次再解相对第 118 号的冲突即可。
3. 更新并推送现有分支，让第 116 号单自动跟上。普通 push，不要 force push。
4. 若远端已有别人刚把第 116 号单接到含 `80cc850` 的主线并推送（`80cc850` 已是祖先），不要重复开单，把现有单 URL、state、分支、SHA 和验证结果写入 RESULT 后结束。
5. 能在不启本机隔离测试库的前提下，跑本地 `vendor/bin/phpunit --testsuite unit`、`vendor/bin/phpstan analyse`（必要时 `--memory-limit=1G`）、`tools/pre-merge.sh --fast`（或仓库同等快档），把结果写入 RESULT。不要为了跑集成或慢档去启隔离库。不要用上一轮相对 `ec6bb87` 的 880 tests 去对新主线的数字。
6. 推送后不要合并，不要关闭这张单，不要发布、不要出生产包、不要部署。

三、禁止

- 不要合入第 116 号单或任何其他单，不要发布，不要出生产包，不要启本机隔离测试库，不要建库。
- 不要做 12k，不要做第 128 号后续，不要另造新项，不要进第 121 号单。另有并行作业 `12k-graceful-drain-1128` 和 `pr113-live-evidence-1128` 仍在跑，不要改它们的分支或工作树，不要打断它们。
- 不要把今天的正式规则改进现有代码；本任务只接到当前主线并解冲突。
- 不要改 mysql-8.4、e2e 已登记的允许失败，不要把检查写成“主线慢档已经全部绿”，也不要把未核完的主线检查写成全部通过。
- 不要打断其他正在跑的作业。不要手动拉起队列。不要强推。

四、交付

RESULT.md 写清：开工时 origin/main 的 SHA（必须含第 118 号单的合并提交 80cc850，或以其为祖先的更新主线）、是否发生冲突、冲突怎么解的、本地检查结果、第 116 号单仍 OPEN 未合并的完整 URL、更新后的分支头 SHA，并写明 `80cc850` 已是祖先、未合入、未发布、未启隔离库。不要把主线慢档写成已经全部绿。

任务目录是 ~/agent-work/assistant/rebase-pr116-after-118-1128/，RESULT.md 必须写在这里。不要写到 rebase-pr116-main-1128/。

最后一行输出：
=== RUN COMPLETE ===
