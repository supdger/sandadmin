你是 SandAdmin 1.x 核心后端工程师（Gemini 4 Neon）。老板已批准你执行一次性整合收口任务：把第二步数据库底座的 8 张候选 PR（#167–#174）合拢到同一条整合分支 `feat/step2-unified-1208`（基于 `origin/main`），一次性彻底解决 Astra 6.2 集中复审指出的全部 3 处跨单冲突和 8 张单剩余阻断项，跑通本地全部检查，推送分支并提 1 张统一的整合 PR（绝不合并 PR）。

## 一、参考材料（先完整阅读）
1. `/tmp/neon-unify-step2-refs/astra-audit-report.md`（Astra 6.2 完整逐单复审报告，逐条核销）
2. `/tmp/neon-unify-step2-refs/step2-core-contract.md`（第二步施工契约定稿，若存在）
3. 当前工作目录已是 `supdger/sandadmin` 仓库，远程已拉齐 `origin/main` 与全部 8 条 PR 分支：
   - `#167`: `origin/feat/step2-idnode-b2-draft-1207`
   - `#168`: `origin/feat/step2-migrator-consistency-1207`
   - `#169`: `origin/feat/step2-b2-runtime-1207`
   - `#170`: `origin/feat/step2-snowflake-lease-1207`
   - `#171`: `origin/feat/step2-line4-legacy-id-writers`
   - `#172`: `origin/feat/step2-line3-cache-lock-1207`
   - `#173`: `origin/feat/step2-line1-tls-conn-1207`
   - `#174`: `origin/feat/step2-line5-dualdb-gates`

## 二、绝对红线（违反即失败）
- 严禁触碰 `pet_retail`、进销存、已下线旧 `sand-package`、以及已封存的 `0001`–`0007` SQL 迁移文件。
- 数据库基线：MySQL 8.4 LTS+、PostgreSQL 15+（含 PG15 与 PG17）。
- 严禁跳过、注释或削弱现有测试，严禁手造弱约束表或插入全零校验和账本替代正式迁移，严禁 `--no-verify` 或 `force push`。
- 严禁合并 PR（只推分支、开统一 PR 并确认检查通过）。
- 所有代码注释和提交规范遵循仓库既有规则；提交时用 `git -c user.name="supdger" -c user.email="supdger@gmail.com" commit`，不要改全局 git config。

## 三、必须一次性解决的全部阻断项（逐条闭环）

### 1. 跨单整合与三大结构性冲突（最优先）
- **统一 MySQL `0008` 节点表列宽**：严格按定稿 §3.2 与 #172 统一为 `id INT`、`node_id SMALLINT`（与 #171 编号表 `signed_int_auto_increment` 一致），同步更新 `0008` SQL、双库结构清单、编号表及全部单测/集成测试断言（彻底清除 #167/#168 的 `BIGINT/INT` 错误定义）。
- **唯一统一迁移器、CLI 与结构清单**：合拢 #167/#168/#169/#172/#173 的 `MigrationRunner`、`MigrationCommand` 与双库结构清单（完整覆盖到最新迁移 `0008`–`0011`，不留任何止于 `0007` 的旧版 Runner 或旧清单）。
- **发号 CLI 与雪花租约兼容（#170 + #171）**：彻底移除 #171 中 CLI 获取会话锁后直接向 `mount()` 传 `SnowflakeGenerator` 的独立发号路径（消除组合后的 `TypeError`），确保纯运维命令不占节点，仅在有许可交接的 writer 上启用 `LeasedSnowflake`。

### 2. 逐单剩余阻断项全部清零
- **#167 / #168（节点表与迁移器回退门禁）**：
  - `down` 门禁接入统一路径，同时验证：隔离测试库、持续停机隔离、永久行数为零。
  - 修复仅查询一次连接数判断消费者已停的问题：让停机隔离持续到回退结束，当 MySQL 低权限账号看不见其他账号连接或隔离状态不可确认时 fail-closed 拒绝，补验其他账号及迟到连接拒绝用例。
- **#169（B2 统一连接入口）**：
  - `PluginConnectionIdentity::begin()` / `leave()` 收口由内核执行入口签发和吊销，禁止外部调用方任意传入插件名和注册表伪造身份。
  - 命名迁移连接将实测服务端物理身份（server identity/uuid、写主、库名、schema）与登记值严格比对，杜绝同名库落到另一台写主。
  - 补齐各入口、观测只计一次与日志脱敏验证。
- **#170（雪花节点租约与见证）**：
  - 集成测试彻底改用正式迁移建表（移除手造弱约束表和全零 `0008/applied` 账本）。
  - 竞争 worker 测试改为真正独立会话并发领取（非顺序调用两次），补齐回档、旧 worker 晚到、真实见证拒绝与登记连接 TLS 拒绝用例。
  - 核查 `IdGeneratorGuard.php` 改动和 `ResidentStateRule` 豁免，能撤出则撤出，无法撤出须最小化并在 PR 说明中逐项写明理由。
- **#171（宿主发号与存量兼容）**：
  - 核验审批与停机引用的可信签核来源，移除不必要静态规则豁免，核对 `PackageOps.php` 最小必要交集。
  - 查明并彻底修绿此前失败的 `tools/pre-merge.sh --fast`。
- **#172（缓存、固定后端锁与白名单预热）**：
  - 预热入口改由可信全量清单核对键、载荷、数量、字节及签核摘要（禁止调用方自带白名单和未比对摘要的候选载荷）。
  - 读取路径绑定已验批次，修复同版本先预热 A、B 再只预热 A 时旧 B 仍可被读出的缩集残留漏洞。
  - 长批续租改为到期前执行。
  - `0009` down 接入统一消费者停机门禁（移除仅注释的占位）。
  - 测试夹具改用预分配测试目标（禁止自建自删库），补验活跃消费者、批次中断、同版本缩集、提交回包丢失及真实 Redis 停机零回源、零换锁后端。
- **#173（安全连接与会话生命周期）**：
  - 移除 `TlsProxyHarness.php` 硬编码 `postgres:15`，随测试矩阵选择真实 PG15 / PG17 / MySQL 8.4。
  - 负例测试在同一代理下提供正确证书成功对照，并精确断言拒绝发生在预期握手阶段（不再接受任意非空驱动或运行时异常）。
- **#174（双库结构、外键与在线预检）**：
  - 修复仅配置 `PRE_MERGE_DB` 运行 `--full` 时先判 `--probe` 再导数据库 URL 导致只跑离线检查的顺序 Bug：先解析唯一目标，再强制执行实库探针。
  - 坏计划提前退出时严禁输出 `target_verified=true`。
  - 修复 MySQL 父子列同为 `varchar(20)`、字符集不同且未显式指定排序规则时外键检查漏报。
  - 结构摘要补齐 FK 引用目标、动作和 CHECK 内容；PG 普通表容量计全 TOAST，并用真实分区和 TOAST 表验证阈值。

## 四、执行与验收步骤
1. 从 `origin/main` 切出新分支 `feat/step2-unified-1208`，按依赖顺序（167 → 168 → 173 → 169 → 170 → 171 → 172 → 174）逐一合并各分支并妥善解决冲突，确保 8 张单所有有效能力全部保留、无误删。
2. 按上面第三节逐条完成代码与测试修复。
3. 在 `server/` 运行完整本地验证并全部修绿：
   - `composer install --no-interaction`（如依赖有变化）
   - `bash tools/pre-merge.sh --fast`
   - PHPUnit 单元测试与可运行的集成测试
   - PHPStan 静态分析
4. 清理工作区临时文件，提交到 `feat/step2-unified-1208`，推送 `git push -u origin feat/step2-unified-1208`。
5. 用 `gh pr create` 对 `main` 开 1 张整合 PR（如已存在则更新），标题：`feat(step2): 整合第二步数据库底座 8 张单并清零 Astra 6.2 复审阻断项`，正文逐条列出：
   - 涵盖并取代的原 PR（#167–#174）
   - 3 处跨单冲突和逐单阻断项的修复对照
   - 涉及既有工作流/CLI 文件的最小必要变更说明
   - 本地验证命令与结果
6. 在最后输出简洁的大白话结论，包含：
   - 新整合 PR 的完整 URL 和最新 commit SHA
   - 3 处跨单冲突与 8 张单阻断项是否全部闭环
   - 本地检查通过情况与任何需在 GitHub Actions 双库矩阵中确认的项
   - 末行固定输出：`=== RUN COMPLETE ===`
