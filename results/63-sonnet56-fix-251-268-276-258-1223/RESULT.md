# 本机 Sonnet 5.6 串行收口根部 PR #251/#268/#276/#258 结果

- 使用模型：`claude-sonnet-5-6-medium`
- PR #251：PR #251 (feat/1x-n01-lifecycle-db-schema-1221) rc=0 head=8ad9fba4
- PR #268：PR #268 (feat/1x-s07-host-frontend-ai-cleanup-and-generic-workbench-1221) rc=0 head=9a10a7ed
- PR #276：PR #276 (feat/1x-n10-host-backend-sandai-strip-1222) rc=0 head=8fe9421f
- PR #258：PR #258 (feat/1x-n05-contract-build-immutable-assembly-1221) rc=0 head=e7494ec9
- 临时代码副本：已自动回收删除

## PR #251 尾部日志
- 补了单测：标记写入失败、目录恢复后进程退出、重复恢复。

**2. 历史插件库降到 `0040`**
- 新增双库逆向回填 `backfill/legacy_plugin_state_to_installed.sql`，在 0041 回退时把 `enabled` 转回 `installed`。
- 停用、安装中、损坏等旧结构表示不了的状态，会在任何回退步骤前整批拒绝，并列出插件名。
- 同步更新了两份结构清单，加了 `0040 → 0104 → 0040 → 0104` 和拒绝回退两个集成用例。

**验证**
- `pre-merge.sh --fast` 本地全过。本机 PHP 默认只给 128M，`check-dev-refs` 会内存溢出，所以我临时调到 1G 跑，没改仓库配置。
- PostgreSQL 在本机临时实例上跑了迁移和插件包集成测试，跑完已停掉并删除。
- MySQL 本机没有现成测试库，靠 PR 的 `mysql-integration-mysql8.4` 验证，两轮都通过。
- CI 首轮有两项失败，重跑后通过。它们是前端 `UsersPage` 的一个用例和 `testIdNodeDownRejectsIdleConsumerSession`（提示仍有活动连接），同一提交的另一轮里这两个任务本来就通过，看起来是偶发。

**一个没处理的相邻问题**
这次只处理了插件状态。如果库里已有新结构才能表示的生命周期申请记录（比如申请人为空，或 `plugin_enable` 这类新类型），回退到 0057 或 0072 一带时仍可能中途失败。这是我看回退 SQL 推断的，没有实测；要补的话，可以用同样的方式加一道回退前检查。

## 模型记录
- 主 Agent：Claude Sonnet 5.6 / medium
- 子 Agent：未使用（全局规则要求派发和独立验收，但本会话规定未经你明确要求不用子代理，所以这次改动没有做独立验收）

## 任务记录
- 已修改：`PackageExecutor`、`PackageJournal`、迁移执行器三个类、双库逆向回填和结构清单、相关测试与语言包、`tools/error-i18n-baseline.json`（删掉一条已不存在的文案）
- 已验证：本地 `pre-merge.sh --fast`、PostgreSQL 集成测试、PR 全部检查
- 已提交/已部署：已提交并推送；未部署，也没做页面人工验收
- 未完成：上面的生命周期申请记录回退问题

## PR #268 尾部日志

**失败原因**
main 新合入的 `a4ab14b1`（#275）在 `AdminInitializer.php` 里给预置角色发了 AI 权限，而本 PR 删掉了这些常量。上一个提交 `67c98cb1` 的同类检查是通过的。要解决，需要把 main 合进本分支并删掉种子里的 AI 权限（不需要 force-push）。这超出了这次的 P1，我没有动。

**合并前需要你决定**
有 10 个宿主权限码不在角色页面的权限树里：`system:file:*`、`system:plugin:index`、`system:task:index`、`system:update:index`、`mcp:dev:*`。页面保存时只提交树里的权限，所以修复后，**在页面上保存一次角色，就会去掉这些权限，而且页面上加不回来**。

main 的种子正好给“管理员”和“审计”预置角色发了其中几个。这两个角色如果可编辑（我推断可以，没有核实），保存一次就可能看不到插件、更新等页面。

- **建议**：把需要给普通角色用的权限补进权限树，和合并 main 一起做。
- **另一种做法**：接受现状，这些权限只给超级管理员用，同时从种子里去掉。

另外，`admin-web` 的 mock 仍按旧规则保留所有树外权限，和后端不一致。

要我接着合并 main、清掉 AI 种子并把权限补进权限树吗？

## 模型记录
- 主 Agent：Claude Sonnet 5.6 / Medium（依据系统提示，未查 `sessions.db`）
- 子 Agent：未使用

## 任务记录
- 已修改：`RoleService.php`、`RoleServicePermissionTest.php`
- 已验证：本地 `pre-merge.sh --fast` 通过；CI 推送轮通过，PR 合并轮 6 项失败
- 已提交/已部署：已提交并推送（作者用仓库当前配置 `supdger@163.com`，带 DCO）；未部署，未做页面人工验收
- 未完成：PR 与 main 的兼容问题、权限树缺项的处理方式

## PR #276 尾部日志
- 删除了 5 个访问已删 AI 页面的 E2E 文件。
- `0015–0040` 的 104 份 SQL 与 `origin/main` 一致。

**验证**
- **双库回归：** 覆盖空库、`0014`、`0025`、完整 `0040` 四种起点。把实现退回旧版后，前三种和新增单测按预期失败。
- **本地：** `pre-merge.sh --fast` 全部通过，菜单冒烟 9 项通过。
- **本地全量 PHPUnit（PG18）：** 2486 项里有 5 项 TLS 测试报错，原因是测试数据库容器启动失败；另有 114 项未完成。
- **MySQL 8.4：** 本地没跑，以 CI 为准。分支本身那组 CI 全部通过，含 MySQL 8.4 和 PG15/17。
- **命名自查：** 没有 FAIL。4 条 WARN 都是原有名称（`isMysqlDataStatement`、`$actualAll`、`$actual`、`testDownDataPreflight…`），没有改。

**需要你决定：与 `main` 的冲突**
- `main` 在 #275 里给 `AdminInitializer.php` 加了 16 处 `AI_*` 权限常量引用，而本分支已经删掉这些常量。
- 文本合并没有冲突，但代码跑不起来，所以合并结果那组 CI 里 phpstan、单测和双库集成测试都失败。`MenuSidebarContractTest` 也有 1 项失败。
- 这不是本次修复引入的。处理它要把 `main` 合进本分支，并清掉种子数据里的 AI 权限和菜单，超出了这次任务，我没有动。
- 建议处理。你同意的话，我在本分支上合并 `main` 并修掉，不需要 force-push。

## 模型记录
- 主 Agent：Claude Sonnet 5.6 / Medium
- 子 Agent：未使用

## 任务记录
- **已修改：** 迁移与就绪检查的 4 个源码文件、2 个测试文件，删除 5 个 E2E 文件。
- **已验证：** 见上；临时 PG 实例和测试产物已清理。
- **已提交/已部署：** 已提交并推送；未部署，也没有做生产环境人工验收。
- **未完成：** 与 `main` 合并后的 CI 失败，等你决定。

## PR #258 尾部日志
**改动**
- `tools/build-release.sh`：在剔除源码、装依赖之后，生成已签名的装配并激活 `current.json`，打包前再验一次签名和文件摘要。
- 启动守卫：修签名问题时发现第二个启动故障。全新安装还没有插件账本表，编译包同样会拒启。现在只有“没有安装锁”时才按零插件处理；已安装的实例读不到账本仍然拒启。
- 测试：新增 `tests/release-assembly-e2e.sh`，用正式脚本出包、解压、启动两次，并接入 `dependency-audit`。另补一条“缺私钥不出包”的单测，更新了两处发版说明。

**验证**
- `bash tools/pre-merge.sh --fast` 全部通过（1966 个单测）。命名自查的 WARN 都在本 PR 之前提交的代码上。
- CI 除 Devin Review 外全部通过。Linux 上的端到端用例确认首装前启动、重启后，守卫与就绪检查是同一代次。
- 本机另测了已安装形态：用现有的 `sand_contract_test` 库，启动和重启都通过。账本里有插件的库（`sandadmin_itest`）按预期拒启。
- 测已安装形态时服务连过这两个测试库，后台任务可能短暂运行过。我在 `sand_test` 建的临时 schema 已删除。

**需要你注意**
1. **发版方式变了**：正式出包必须加 `--assembly-signing-key-file` 和 `--assembly-signing-key-id`，公钥要在 `--package-trust-root` 给的信任根里。缺私钥直接失败；`--self-check` 仍可不带，会用临时密钥。
2. **已装插件的实例不能直接用这个包升级**：包里的装配是零插件的，这类实例启动会被拒。要支持升级，需要在目标机上重新生成并签署装配，这次没做，建议在合并或发版前定方案。
3. **分支可能还会有新提交**：Devin Review 显示 “Devin is fixing 5 findings”，我没看到这 5 条的内容。它如果推了提交，合并前需要再看一遍。

## 模型记录
- 主 Agent：Claude Sonnet 5.6 / Medium
- 子 Agent：未使用

## 任务记录
- 已修改：上述脚本、启动守卫、插件集合读取、测试、CI 工作流和两处文档，共 8 个文件
- 已验证：`pre-merge --fast`、`build-release.sh --self-check`、端到端脚本（本机和 CI）
- 已提交/已部署：已提交并推送；未部署，未做生产环境人工验收
- 未完成：已装插件实例的升级方案；Devin Review 结果待看

=== RUN COMPLETE ===
