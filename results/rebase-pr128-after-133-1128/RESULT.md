# PR #128 接主线结果（rebase-pr128-after-133-1128）

## 结论

- PR：<https://github.com/supdger/sandadmin/pull/128>
- PR 状态：**OPEN，未合并，未关闭**（2026-11-28 18:19 PST 查询）
- 分支：`feat/safefs-1128`
- 更新后分支头：`f339aaa38cf6d30e9e0f4a350067f2fb93826863`
- 开工时 `origin/main`：`53f9044a51e370b37d250c2805e942ecdb497531`（第 133 号单合并提交）
- 收口时 `origin/main` 仍是：`53f9044a51e370b37d250c2805e942ecdb497531`
- `53f9044a51e370b37d250c2805e942ecdb497531` 已是分支祖先：`yes`；实际为合并提交第二父提交
- behind：`0`（`git rev-list --left-right --count origin/main...origin/feat/safefs-1128` = `0	4`）
- 本单仍有独有改动：相对 `origin/main` diff 为 14 个文件、2126 行新增、154 行删除；不是空推
- 操作方式：全新 clone 工作树，`git merge origin/main` 普通合并，普通 `git push origin feat/safefs-1128`；未 rebase、未强推、未 `reset --hard`、未 `--no-verify`
- 未合并 PR、未发布、未出生产包、未部署、未启本机隔离测试库、未建库

## 冲突与解法

发生冲突的文件 3 个：

1. `server/src/Module/Package/PackageArchive.php`
   - 保留第 128 号单：SafeFs 根内限定、lstat 拒软链、流式解包、条目数/解压总大小/archive amplification 三限、伪造声明尺寸复核、失败回收。
   - 并入主线第 116 号单：zip 任意位置 `migrations` 目录段拒收、manifest 非空 `migrations` 字段拒收、`error_code=PLUGIN_MIGRATIONS_FORBIDDEN` 结构化透传。
   - 冲突解法：在 SafeFs 规范化路径段模型上恢复 migrations 判定与 error_code 返回形状；migrations 名单比较随本单既有口径大小写归一。

2. `server/src/Module/Package/PackageExecutor.php`
   - 保留第 128 号单：zip 先复制进操作独占 `iso-*` 隔离目录，验签/inspect/unpack 只操作隔离副本；插件目录、备份、暂存、恢复与清理改走 SafeFs 守卫。
   - 并入主线：构建闸改用 `BuildKind`/build manifest，验签改用 `PackageTrustStore`，结果 shape 增加 `error_code`。
   - 冲突解法：隔离执行链适配主线信任根接口，删除旧 `pubkeyFile` 参数路径，`inspect` 的 migrations error_code 继续向 install/upgrade 结果透传。

3. `server/tests/Unit/Module/Package/PackageArchiveTest.php`
   - 保留第 128 号单全部 SafeFs/zip bomb/伪造尺寸/回收测试。
   - 并入主线第 116 号单 migrations/error_code 测试，形成并集。

另有一处自动合并后的语义错位手工修正（非冲突文件）：`server/tests/Unit/Module/Package/PackageExecutorTest.php` 中第 128 号单隔离目录清理测试仍按旧 `pubkeyFile` 验签接口传参；已改为按主线 `PackageTrustStore` 接口写坏签名 sidecar，仍验证验签失败后 `iso-*` 无残留。

主线其他内容未做范围外改动；第 117 号出站扫描、第 113 号路由权限门禁、第 133 号摘流均随 `origin/main` 进入本分支。

## 本地验证（未启隔离库）

在 merge commit `f339aaa38cf6d30e9e0f4a350067f2fb93826863` 上执行：

- `cd server && vendor/bin/phpunit --testsuite unit`
  - 结果：**OK (1015 tests, 7757 assertions)**
- `cd server && vendor/bin/phpstan analyse --memory-limit=1G`
  - 结果：**OK，No errors**（637/637）
- `tools/pre-merge.sh --fast`
  - 第一轮：前端 `src/components/form/UserSelect.test.tsx` 单项偶发失败（`onChange` 未捕获，1 failed / 535 passed / 2 skipped）；该单测文件单独重跑通过（3/3）。
  - 第二轮完整重跑：**全部门禁通过**。其中前端 vitest 为 125 个文件通过、536 passed / 2 skipped；PHPUnit unit 为 OK (1015 tests, 7757 assertions)。
  - 注：本地偶发是 `UserSelect`，不是 IconPicker；未另开修复单。
- 命名与注释机械自查（对 `origin/main...HEAD` 三点 diff）：
  - `python3 tools/naming_check.py code --diff <diff>`：exit 0，无 FAIL/WARN。
  - `python3 tools/naming_check.py notes --diff <diff>`：exit 0；INFO 注释占比 11.5%（185/1614），无 FAIL。
  - `python3 tools/naming_check.py terms tools/naming-terms.tsv --diff <diff>`：exit 0，无 FAIL/WARN。
  - `python3 tools/naming_check.py sql`：exit 0；本 diff 无 SQL/迁移文件。

日志留存于任务目录：

- `phpunit-unit.log`
- `phpstan.log`
- `pre-merge-fast.log`（第一轮，含 UserSelect 偶发失败）
- `userselect-vitest-rerun.log`
- `pre-merge-fast-rerun.log`（第二轮全过）
- `naming-check.log`

## 推送后远端核验

命令结果（推送后 fetch；收口前再次 fetch，`origin/main` 未前进）：

```text
origin/main=53f9044a51e370b37d250c2805e942ecdb497531
origin/feat/safefs-1128=f339aaa38cf6d30e9e0f4a350067f2fb93826863
53f9044a51e370b37d250c2805e942ecdb497531 is ancestor of origin/feat/safefs-1128: yes
git rev-list --left-right --count origin/main...origin/feat/safefs-1128 = 0	4
```

`git show -s --format='%H %P %s' HEAD`：

```text
f339aaa38cf6d30e9e0f4a350067f2fb93826863 5900de1e0792cc5e263ce8f6a45812735a2e47c9 53f9044a51e370b37d250c2805e942ecdb497531 Merge branch 'main' into feat/safefs-1128
```

`gh pr view 128` 最终核验（2026-11-28 18:19 PST）：

- url：<https://github.com/supdger/sandadmin/pull/128>
- state：`OPEN`
- mergedAt：`null`
- closedAt：`null`
- base：`main`
- headRefName：`feat/safefs-1128`
- headRefOid：`f339aaa38cf6d30e9e0f4a350067f2fb93826863`
- mergeable：`MERGEABLE`
- mergeStateStatus：`UNSTABLE`

GitHub 检查只作状态记录，不作为本地验收替代；**没有写成全部绿**：

- `merge-gates.yml` 同时挂 `push` 与 `pull_request`，所以同一 SHA 有两组同名单 check。
- `pull_request` 组 `merge-gates` run `46214485496`：`快档：pre-merge --fast` **pass**；`phpunit`、`phpstan`、`security-regression` pass。
- `push` 组 `merge-gates` run `46214481664`：`phpunit`、`phpstan`、`security-regression` pass；`快档：pre-merge --fast` **fail**。
- `dependency-audit` 两组均 pass。
- `push` 组快档第一次失败：vitest 125 个测试文件与 536 个测试均 passed，但进程出现 Semi Tooltip 未处理 `TypeError: Cannot read properties of null (reading 'nodeType')`；日志中的来源文件包括 `src/pages/org/depts/DeptsPage.test.tsx` 与 `src/components/common/IconPicker.test.tsx`。
- 按任务要求已对失败 run 执行一次 `gh run rerun 46214481664 --repo supdger/sandadmin --failed` 重跑快档；重跑仍在 vitest 末尾因同类 Semi Tooltip `nodeType` 未处理异常失败，本次日志来源为 `src/pages/org/depts/DeptsPage.test.tsx`，未出现 IconPicker 来源项。未改代码、未另开修复单。
- 因 `push` 组这一条快档仍为 fail，PR rollup 最终是 `UNSTABLE`；同 SHA 的 `pull_request` 组快档已经 pass，本地完整快档第二轮也已 pass。慢档/集成套件未运行，未把主线慢档写成全部绿。

远端状态与失败摘录留存：

- `github-final-status.log`
- `github-fast-flake.log`

## 边界声明

- 只更新第 128 号单对应分支，没有开新单。
- 没有合并、关闭、发布、出生产包或部署。
- 没有进入或改动第 121/124/123/120/95/96/79/127 号单。
- 没有做第 128 号后续范围（文件操作静态最小规则、导出和清理改走 SafeFs）。
- 没有启用本机隔离测试库或建库；集成/慢档未运行。
