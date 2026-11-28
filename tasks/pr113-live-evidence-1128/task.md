【任务】把第 113 号单接到已含第 117 号的主线，并按裁定补进程存活探针证据（只更新这张单，不合入）

模型必须用 swe-2-1-high（写在同目录 model.txt）。你是执行者，不是合并者。

一、背景

第 113 号单 https://github.com/supdger/sandadmin/pull/113 上次接线作业（rebase-pr113-main-1128）接到的是当时主线 `1cd67b2a478c426346f1ac4bc55e5c5b32435717`。当前 head 为 `b6fe43e90d67dca5b68525df55f5c5026a992118`（merge 双亲为旧 head `7e70541d600de2f704b3f838b49146a39805ae4c` 与 `1cd67b2`）。此后第 117 号已合入，当前主线头为 `ec6bb8798b153ebe09b07641d08dc2551b31db16`。相对该主线，本单 diverged、ahead 6 behind 5，GitHub 为 CONFLICTING/DIRTY。技术总监已独立核证，现在不合。

不合原因有两层：一是尚未接到已含第 117 号的主线，且两边都改了 pre-merge.sh；二是该 SHA 上两组快档均为 failure，不要在必过检查红灯上合。

快档失败是两项，不要写成只有一项：
1. `check-route-permission`：`FAIL 契约 get /health/live（healthLive）: x-permission=public（须自带门禁证据），但 handler Sandadmin\Http\HealthController::live 可达代码中未见对应判定调用`。这是实打实的门禁失败。
2. vitest 在 125 files / 536 passed、2 skipped 之后出现 IconPicker 的 unhandled TypeError（nodeType），FAIL: vitest。与第 114/129 号同类偶发；本单相对 1cd67b2 的 diff 不含 web 文件，不另开修复单。补证据并接到新主线后若再红，在 RESULT 里写明，不要擅自开修复单或改前端。绿了再交给技术总监验收。

同日志：phpstan No errors；unit 曾为 `OK (815 tests, 7197 assertions)`。这是未含第 117 号出站测试的 1cd67b2 基数，接到新主线后不要再用 815 去对 872。

二、目标

在现有分支 `feat/route-permission-gate` 上做两件事，然后普通推送，保持第 113 号单 OPEN、未合并：

A. 把当前 origin/main 合进本分支。开工时先 git fetch origin，origin/main 必须已是 `ec6bb8798b153ebe09b07641d08dc2551b31db16` 或其后代。执行 `git merge origin/main`（不要 rebase、不要强推、不要 reset --hard、不要 --no-verify）。合入后本分支必须把 `ec6bb87` 当作祖先，不能只停在 `1cd67b2` 就交差。

B. 按技术总监裁定补进程存活探针证据（见第三节）。这是本任务必须做的范围，不是借机加新功能。

不要新开一张重复单。不要合入、不要关闭这张单，不要发布、不要出生产包、不要部署，不要启隔离库、不要建库。

三、存活探针裁定（必须按此改，不要自行另选方案）

- 不准放宽现有 public 证据规则，不准给 `/health/live` 加路径白名单，不准给探针加登录，不准改成只允许本机访问（负载均衡和看门狗要从外面探活）。也不要让门禁去认裸词或注释。
- `/health/live` 按现有设计就是进程存活探针：不查库、不鉴权、固定路径、只回简单状态。现有 public 证据形态（404/403、回环、令牌/挑战、DevBuild）套不上这类探针，这是口径缺口，不是探针写错。
- 应新增一类窄的、可静态识别的「进程存活探针」证据：在 handler 里调用一个专门方法（只认调用形态），门禁只认这个方法；该方法须约束不读请求体/查询参数做分支、不查库、不吐敏感信息、只回固定形态。`HealthController::live` 走这个方法。
- `/health/ready` 若尚未在本单范围内，不要顺便改语义；若接主线后也声明 public 且同样缺证据，单独按就绪探针处理，不得与 live 混成一条豁免。
- 接主线时 `tools/pre-merge.sh` 必须保留当前主线（含第 117 号出站扫描）的门禁结构，在约定位置插入路由权限门禁（契约一致性之后、危险函数扫描之前），不能把出站扫描挤掉。`tools/dev-only-paths.txt` 继续保留两边意图（同时保留 `rm tools/check-route-permission.php` 与主线已有剔除项，含 `rm tools/check-no-dev-login.php`）。

四、做法

1. 从 origin 更新后，在 `feat/route-permission-gate` 上 `git merge origin/main`，解开冲突，保留两边已有意图，并满足第三节对 pre-merge.sh 与 dev-only-paths.txt 的要求。
2. 按第三节补进程存活探针证据，并补相应静态门禁识别与测试，使 `check-route-permission` 对 `/health/live` 不再因缺证据失败。不要放宽规则，不要加路径白名单。
3. 不要新开重复单，普通 push 现有分支。若远端已有别人刚把第 113 号接到 `ec6bb87` 并补了同等证据，不要重复开单，把现有单 URL、state、分支、SHA 与验证结果写入 RESULT 后结束。
4. 能在不启本机隔离测试库的前提下，跑本地 `vendor/bin/phpunit --testsuite unit`、`vendor/bin/phpstan analyse`、`tools/pre-merge.sh --fast`，把结果写入 RESULT。不要为了跑集成或慢档去启隔离库。接到新主线后，unit 基数会变，不要再用 815 去对 872。
5. 推送后不要合并，不要关闭这张单，不要发布、不要出生产包、不要部署。
6. IconPicker 偶发红灯：不另开修复单，不改前端。若快档因此再红，在 RESULT 写明，不要当成这次证据没补上。

五、禁止

- 不要合入第 113 号单或任何其他单，不要发布，不要出生产包，不要启本机隔离测试库，不要建库。
- 不要做 12k，不要做第 128 号后续，不要进第 121 号，不要另造新项（包括不要为 IconPicker 另开修复单）。
- 不要改并行作业的分支或工作树：`12k-graceful-drain-1128`（`feat/graceful-drain`、`feat/graceful-drain-1128`）、`rebase-pr118-main-1128`（`feat/observability-base`）、`rebase-pr116-main-1128`（`feat/package-reject-migrations`）。这些作业可能仍在跑或排队，不要打断、不要插队挤掉。
- 不要改 mysql-8.4、e2e 已登记的允许失败，不要把检查写成“主线慢档已经全部绿”，也不要把未核完的主线检查写成全部通过，不要把快档写成全部通过（除非你本地重跑确实全过，且写明 IconPicker 是否出现）。
- 不要打断其他正在跑的作业。

六、交付

RESULT.md 写清：开工时 origin/main 的 SHA（必须含第 117 号合并提交 ec6bb87）、是否发生冲突、冲突怎么解的、存活探针证据怎么落地（方法名、门禁如何只认调用形态、live 是否走该方法、是否改了 ready）、本地 unit/phpstan/pre-merge --fast 的命令、退出码和关键输出、第 113 号单仍 OPEN 未合并的完整 URL、更新后的分支头 SHA，并写明未合入、未发布、未启隔离库。不要把主线慢档写成已经全部绿。不要把快档失败写成只有一项。

任务目录是 ~/agent-work/assistant/pr113-live-evidence-1128/，RESULT.md 必须写在这里。不要复用或改写 ~/agent-work/assistant/rebase-pr113-main-1128/。

最后一行输出：
=== RUN COMPLETE ===
