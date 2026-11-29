【任务】把第 123 号未合并单接到已含第 133 号的当前主线（只更新这张单，不合入）

模型必须用 swe-2-1-high（写在同目录 model.txt）。你是执行者，不是合并者。不要复用旧作业目录 12y-skill-docs-totp-mysql-1128、12y-sync-docs-2fa-mysql-1119 或其他旧工作树。

一、目标

把 https://github.com/supdger/sandadmin/pull/123 （按 11-19 口径同步双因素与 MySQL 下限）接到当前主线。入队前 2026-11-28 18:14 PT 用 gh 核过，当时 origin/main 尖是 `53f9044a51e370b37d250c2805e942ecdb497531`（第 133 号单的合并提交）。开工前再 fetch 并核一次 main 尖；若已更新，按当时最新尖接，但仍必须包含 `53f9044` 这个祖先。必须把当前 main 合进第 123 号分支，使收口时的最新主线尖成为祖先且 behind 为 0。不要只接到更早的主线就交差。若收口时主线因第 122 或 126 号被合并而更新，按当时最新尖再接一次。

只做文档和 skill 口径同步。不要改实现代码，不要改已定口径。

- 现有分支：`docs/skill-totp-mysql-1128`
- 现有 head：`e4d5a013ffabee5e0c0f34ed85ada99cc73d1072`（开工时以 origin 上该分支最新头为准，不要回退）
- 不要新开一张重复单。

二、做法

1. 从 origin 更新。在全新 clone 的工作树上检出 `docs/skill-totp-mysql-1128`，执行 `git merge origin/main`（不要 rebase、不要强推、不要 reset --hard、不要 --no-verify）。
2. 若有冲突：只做解开冲突，两边意图都要留。只处理文档和 skill 口径冲突，不要改实现代码，不要改已定口径。
3. 不要扩大范围。
4. 更新并推送现有分支，让第 123 号单自动跟上。普通 push，不要 force push。
5. 若远端已有别人刚把第 123 号单接到含当时最新 main 的主线并推送（最新主线尖已是祖先且 behind 为 0），不要重复开单，把现有单 URL、state、分支、SHA 和验证结果写入 RESULT 后结束。
6. 若解冲突后本单已无独有改动，停下来写进 RESULT，不要空推。
7. 推送后不要合并，不要关闭这张单，不要发布、不要出生产包、不要部署。

任务目录是 ~/agent-work/assistant/rebase-pr123-after-133-1128/，RESULT.md 必须写在这里。不要写到 12y-skill-docs-totp-mysql-1128/ 或其他旧目录。

三、禁止

- 任务目录必须全新 clone 工作树，不要复用旧作业目录或旧工作树。不要碰 `/Users/code/project/sandadmin`、`/Users/code/test/sandadmin`，不要动老板开着的窗口。
- 不要 rebase 改写历史，不要强推，不要 `reset --hard`，不要 `--no-verify`。普通 `git merge origin/main`，普通 push。
- 只推现有分支、更新原 PR。不要开新单，不要合并，不要关闭这张单，不要发布，不要出生产包，不要部署，不要启本机隔离测试库，不要建库。
- 不要扩大范围。不要改实现代码。不要做第 128 号后续（文件操作静态最小规则、导出和清理改走 SafeFs）。不要进第 121 号单。不要开工第 120 号单。不要动第 95、96、79 号单。不要再接或重开第 127 号单。不要做 1-3 仓库设置，不要把今天的正式规则改进现有代码。不要另造新开发项。
- 不要改第 128 号正在跑的作业（rebase-pr128-after-133-1128）的分支、工作树或范围，不要插队挤掉它。本批两项会与它并行，各管各的单。
- 不要打断其他正在跑的作业。不要手动拉起队列。
- 不要改 mysql-8.4、e2e 已登记的允许失败，不要把检查写成“主线慢档已经全部绿”，也不要把未核完的主线检查写成全部通过。
- IconPicker 若再出现偶发 TypeError，写明并重跑快档；不要另开修复单。
- phpstan 必要时加 `--memory-limit=1G`。不要用本地或快档 unit 数字冒充 CI phpunit（unit+contract）套件。

四、交付

能在不启本机隔离测试库的前提下，跑本地 `vendor/bin/phpunit --testsuite unit`、`vendor/bin/phpstan analyse`（必要时 `--memory-limit=1G`）、`tools/pre-merge.sh --fast`（或仓库同等快档），把结果写入 RESULT。不要为了跑集成或慢档去启隔离库。

RESULT.md 写清：开工时 origin/main 的 SHA（必须含入队时核到的主线尖 `53f9044`，或以其为祖先的更新主线）、是否发生冲突、冲突怎么解的、本地检查结果、该单仍 OPEN 未合并的完整 URL、更新后的分支头 SHA，并写明收口时的最新主线尖已是祖先、behind 为 0、未合入、未发布、未启隔离库。若收口时主线因第 122 或 126 号被合并而更新，按当时最新尖再接一次，不要只接到旧主线。若解冲突后本单已无独有改动，停下来把这一情况写进 RESULT，不要空推。不要把主线慢档写成已经全部绿。

官方收口后只报独立验收材料；只开单不合，合不合由技术总监定。

最后一行输出：
=== RUN COMPLETE ===
