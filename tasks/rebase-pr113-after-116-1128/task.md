【任务】把第 113 号未合并单再接到已含第 116 号的当前主线（只更新这张单，不合入）

模型必须用 swe-2-1-high（写在同目录 model.txt）。你是执行者，不是合并者。不要复用旧作业目录 rebase-pr113-main-1128、pr113-live-evidence-1128 或 rebase-pr113-after-118-1128。

一、目标

上一轮作业 rebase-pr113-after-118-1128 已把 https://github.com/supdger/sandadmin/pull/113 接到当时主线 `80cc850aa3acb06a267cd460dbce8cc7f9bbe883`（含第 118 号）。这还不够。第 116 号单已于 2026-11-28 12:55:09 PT 合入，当前 origin/main 头是 `7240c5ebfc8b9cdbd5b5a3c8793223f495239763`（parents 为 `80cc850` 与 `0e8dee5`）。必须再把当前 main 合进第 113 号分支，使 `7240c5e` 成为祖先。不要只停在 `80cc850` 或更早的 `ec6bb87` 就交差。若 fetch 后 origin/main 又前进，以当时最新 main 为准，但仍必须包含 `7240c5e` 这个祖先。

本轮只接到当前主线并解冲突。存活探针证据已经在当前 head 落地，不要重做设计，不要放宽规则，不要借机加新功能。

- 现有分支：`feat/route-permission-gate`
- 现有 head：`e7ec20ec2ee4123a3422cdb20096d3e1711e83bb`（merge 提交，parents 为 `00ab02f` 与 `80cc850`）
- 开工时相对当前 main（7240c5e）为 diverged，ahead 10 behind 4。必须把当前 main 合进本分支并推送，不能跳过。
- 不要新开一张重复单。

二、做法

1. 从 origin 更新。在 `feat/route-permission-gate` 上执行 `git merge origin/main`（不要 rebase、不要强推、不要 reset --hard、不要 --no-verify）。
2. 若有冲突：只做解开冲突，保留两边已有意图。尤其是：
   - `tools/pre-merge.sh` 必须保留当前主线（含出站扫描）的门禁结构：在契约一致性之后、危险函数扫描之前插入路由权限门禁，不能把出站 HTTP 原语扫描挤掉。
   - `tools/dev-only-paths.txt` 继续保留两边意图。
   - 不准放宽现有 public 证据规则，不准给 `/health/live` 加路径白名单，不准给探针加登录，不准改成只允许本机访问，不准让门禁去认裸词或注释。不要把 `/health/ready` 与 live 混成一条豁免。
3. 更新并推送现有分支，让第 113 号单自动跟上。普通 push，不要 force push。
4. 若远端已有别人刚把第 113 号单接到含 `7240c5e` 的主线并推送（`7240c5e` 已是祖先），不要重复开单，把现有单 URL、state、分支、SHA 和验证结果写入 RESULT 后结束。
5. 能在不启本机隔离测试库的前提下，跑本地 `vendor/bin/phpunit --testsuite unit`、`vendor/bin/phpstan analyse`（必要时 `--memory-limit=1G`）、`tools/pre-merge.sh --fast`（或仓库同等快档），把结果写入 RESULT。不要为了跑集成或慢档去启隔离库。不要用旧的 815、883 或上一轮 911 去对新主线的数字。IconPicker 若再出现偶发 TypeError，写明并重跑快档；不要另开修复单。
6. 推送后不要合并，不要关闭这张单，不要发布、不要出生产包、不要部署。

三、禁止

- 不要合入第 113 号单或任何其他单，不要发布，不要出生产包，不要启本机隔离测试库，不要建库。
- 不要做 12k，不要做第 128 号后续，不要另造新项，不要进第 121 号单。另有并行作业 `12k-graceful-drain-1128` 仍在跑，不要改它的分支或工作树，不要打断它。
- 不要把今天的正式规则改进现有代码；本任务只接到当前主线并解冲突，并保住已落地的存活探针证据与门禁结构。
- 不要改 mysql-8.4、e2e 已登记的允许失败，不要把检查写成“主线慢档已经全部绿”，也不要把未核完的主线检查写成全部通过。
- 不要打断其他正在跑的作业。不要手动拉起队列。不要强推。

四、交付

RESULT.md 写清：开工时 origin/main 的 SHA（必须含第 116 号单的合并提交 7240c5e，或以其为祖先的更新主线）、是否发生冲突、冲突怎么解的、本地检查结果、第 113 号单仍 OPEN 未合并的完整 URL、更新后的分支头 SHA，并写明 `7240c5e` 已是祖先、未合入、未发布、未启隔离库。不要把主线慢档写成已经全部绿。

任务目录是 ~/agent-work/assistant/rebase-pr113-after-116-1128/，RESULT.md 必须写在这里。不要写到 rebase-pr113-after-118-1128/ 或其他旧目录。

最后一行输出：
=== RUN COMPLETE ===
