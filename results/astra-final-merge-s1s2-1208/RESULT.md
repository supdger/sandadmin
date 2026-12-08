# 第一步尾巴(#165) + 第二步整合(#189, #188) Astra 6.2 终审与审放结果

- 已通过 Astra 6.2 终审并实际合入主干：无
- 通过但暂未合入（待 rebase 或 CI 补绿）：无
- Astra 6.2 原始推荐合并顺序：NONE
- Astra 退出码：0

---

MERGE_ORDER: NONE

## 1. 整体终审结论

**通过 0 张，打回 3 张。** 三张 PR 的归档快照各有 16/16 条成功记录，均覆盖 PG15、PG17、MySQL 8.4、`pre-merge --fast`、PHPUnit、PHPStan、security-regression、dependency-audit，每类两条。阻断来自候选代码、测试覆盖及候选之间的实际冲突。

| PR | 审计绑定的 HEAD | 裁决 | 决定性证据 |
|---|---|---|---|
| #165 | `d1133aebea89df183d11c53cd1f76b8b1a6812ab` | **REJECT** | 硬编码门禁覆盖构建工具文案，并夹带前端运行时补丁。[CI 快照](</Users/supdger/agent-work/assistant/astra-final-merge-s1s2-1208/prs/pr-165.meta.txt>) |
| #189 | `1ae07d5681caffc96814e791fccaba9725f10e2f` | **REJECT** | 三处跨单冲突已消除，插件身份签发、回退隔离和外键门禁等旧阻断仍在。[CI 快照](</Users/supdger/agent-work/assistant/astra-final-merge-s1s2-1208/prs/pr-189.meta.txt>) |
| #188 | `4359b57c75fc69135f87c04d85e0014a632f263d` | **REJECT** | 删除预检存在版本竞态，与 #189 的只读三方比对有 27 个文件出现冲突标记。[CI 快照](</Users/supdger/agent-work/assistant/astra-final-merge-s1s2-1208/prs/pr-188.meta.txt>) |

**四项范围红线均通过。** 三张候选均未改动 `pet_retail`、进销存、已下线旧 `sand-package` 或双库正式迁移目录中封存的 `0001`–`0007` SQL。#189 有一个 `0007` 同名测试夹具，位于 `server/tests/`。#189 的输入 diff 为 0 字节，本轮按完整 Git 对象核查。GitHub 实时查询受网络限制，提权查询返回 `Rejected("approval request failed")`，因此 SHA 和 CI 结论绑定所给快照。本轮未修改文件、执行迁移、重跑 CI、合并或部署。

## 2. 逐单裁决

### #165 · REJECT

**PHPMailer 告警已核销。** 审计基线 `main@d7ae54e4` 已通过 #162 将 PHPMailer 从 `7.1.1` 升至 `7.4.1`。#165 的两次 dependency-audit 均通过。中文默认文案已接入生成器，单测也实际调用仓库硬编码门禁。剩余阻断有三项。[基线锁文件](https://github.com/supdger/sandadmin/blob/d7ae54e4ccc039c4a02874abf29eec6f243cf3b5/server/composer.lock#L3247-L3252) · [门禁测试](</Users/supdger/agent-work/assistant/astra-final-merge-s1s2-1208/prs/pr-165.diff:1896>)

- 扫描器递归检查整个 `server/src` 的中文字面量。基线已把契约生成器写入文件头的“源哈希”“请勿手改”纳入管控，后续只改构建提示也会触发接口错误文案门禁。应将检查收回到会进入接口响应的文案，并补一个构建提示不触发门禁的用例。[扫描范围](</Users/supdger/agent-work/assistant/astra-final-merge-s1s2-1208/prs/pr-165.diff:1980>) · [基线实例](</Users/supdger/agent-work/assistant/astra-final-merge-s1s2-1208/prs/pr-165.diff:2463>)
- `SessionExpiredException`、`UnauthenticatedException` 和 `FileException` 新增了从 Domain 到 `Application\Error\ErrorText` 的反向依赖。应在响应装配处解析语言包，让领域异常保留错误码和业务参数。[领域异常差异](</Users/supdger/agent-work/assistant/astra-final-merge-s1s2-1208/prs/pr-165.diff:898>)
- 两项 Semi Design 补丁改变 DOM 元素识别和 Tooltip 定时器的运行时行为，超出本单范围。应移出本单，独立验证。[前端补丁差异](</Users/supdger/agent-work/assistant/astra-final-merge-s1s2-1208/prs/pr-165.diff:3637>)

### #189 · REJECT

**上一轮三处跨单冲突已核销 3/3。** MySQL `0008` 的 SQL、编号约定及断言已统一为 `id INT / node_id SMALLINT`。候选只有一套迁移 Runner、CLI 和双库结构清单，结构状态覆盖 `0000`–`0011`。运维 CLI 已移除直接挂载 `SnowflakeGenerator` 的路径，生产挂载使用 `LeasedSnowflake`，原 #170/#171 的 `TypeError` 调用组合已消失。[MySQL DDL](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/server/database/migrations/mysql/0008_create_id_node.sql#L7-L8) · [迁移清单](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/server/database/migrations/schema-contract.json) · [CLI](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/server/src/Task/TaskCli.php#L39-L50)

| 原单 | 已核销 | 剩余必须修复或补证 |
|---|---|---|
| #167 | MySQL 列宽和断言一致，`forPlugin()` 已接身份对象，`0008` down 已走统一 Runner。 | 本单剩余的消费者停机条件与 #168 共用，见下一行。[统一回退入口](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/server/src/Infra/Migration/MigrationRunner.php#L728-L739) |
| #168 | PG、MySQL 均已加表锁并复核零行，MySQL 增加全局 `PROCESS` 权限检查。 | 会话计数是一个时点的观察。持有表锁仍允许新消费者连入库。现有用例覆盖同账号提前连入，未证明其他账号和预检后才连入的消费者在整个回退窗口受到隔离。[会话检查](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/server/src/Infra/Migration/MigrationRunner.php#L923-L969) · [现有用例](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/server/tests/Integration/Infra/Migration/RemainingMigrationTest.php#L126-L140) |
| #169 | 回调结束会吊销身份；迁移连接已比对物理服务器、数据库和 schema，并探测写主。 | 公开执行入口接受调用方提供的注册表和插件名，只验证该名称已安装。生产调度入口未证明当前调用者归属。数据库实测账号也只判非空，读写槽测试共用同一 URL。须补内核签发、预期角色比对，以及 HTTP、任务、文件入口的真实角色隔离、观测计数和脱敏证据。[身份签发](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/server/src/Infra/Db/Connection/PluginExecutionScope.php#L18-L43) · [目标比对](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/server/src/Infra/Migration/MigrationCommand.php#L390-L404) |
| #170 | 已用正式 `0008` 账本、独立进程竞争同一节点；已有迟到旧 owner 和不安全 TLS 配置拒绝用例。 | 回档用例通过 `UPDATE` 清水位，拒绝用例使用进程内 `FakeIdWindowWitness`。两者均未证明业务库实际恢复后，独立见证仍保有可信水位并拒绝重新发号。[回档与拒绝用例](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/server/tests/Integration/Infra/Id/IdNodeRepositoryTest.php#L159-L226) · [见证夹具](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/server/tests/Integration/Infra/Id/IdNodeRepositoryTest.php#L267) |
| #171 | 运维 CLI 独立发号已移除，生产排干证明已用 Ed25519 验签，最终提交两条快档均成功。 | `ResidentStateRule` 对 `LeaseSecretStore::$values`、`LegacyIdPolicy::$current` 新增豁免，未见上一轮要求的独立审定。应撤出或补审。最终快档结果可核销，旧失败的具体归因仍缺记录。[签核验证](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/server/src/Infra/Id/LegacyIdPolicy.php#L487-L520) · [新增豁免](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/server/phpstan/ResidentStateRule.php#L45-L52) |
| #172 | 已比对全量载荷摘要、按激活批次限制可读键、提前续租；迁移测试改用预分配目标，并覆盖已连接消费者。 | 公开的 `fromAllowlist()` 仍允许同一调用方提供白名单和候选。缩集测试直接构造激活记录，Redis 故障测试使用替身。须封住自供白名单入口，并补真实预热缩集、首批提交后中断、锁提交回包丢失，以及真实 Redis 停机时零回源、零换锁后端的证据。[白名单入口](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/server/src/Infra/Cache/CachePrewarmDataset.php#L78-L98) · [Redis 故障用例](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/server/tests/Integration/Infra/Cache/RedisCacheFailureTest.php#L77-L83) |
| #173 | 已增加 PG 主版本探测、TLS 错误分类，并接入统一 Runner、CLI 和清单。 | 错主机、过期证书和明文负例经过代理，成功对照却直连后端，无法排除代理自身握手故障。版本探测异常还会静默使用 PG15。须让成功对照经过同一代理，并在 PG17 作业无法确认版本时使测试失败。[成功对照](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/server/tests/Integration/Infra/Db/DatabaseTlsTransportTest.php#L92-L98) · [版本回退](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/server/tests/Support/TlsProxyHarness.php#L183-L206) |
| #174 | `--full` 已先解析目标再传 `--probe`，坏计划不再报告已核验，结构摘要已纳入 FK 动作和 CHECK，PG 容量已计入 TOAST。 | 对同一对字符集不一致的 `varchar(20)` 外键，只读运行候选检查器时，`DEFAULT CHARSET` 能报错，等价的 `DEFAULT CHARACTER SET` 返回零错误。MySQL 摘要还缺 FK 引用目标的 schema。真实分区与 TOAST 测试断言了字节数，尚缺越过阈值时门禁拒绝的断言。[字符集解析](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/tools/check-db-schema.php#L453-L467) · [结构摘要](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/tools/check-db-change.php#L475-L481) · [容量测试](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/server/tests/Integration/Infra/Migration/OnlineChangeProbeTest.php#L175-L215) |

**合入后的慢档还有一个确定的配置缺口。** `main` 推送触发的三库慢档调用迁移 CLI 时只传 `DB_TYPE` 和 `DB_MIGRATION_URL`，没有登记新的必填项 `DB_MIGRATION_SERVER_ID`。CLI 遇到空值会拒绝执行。该慢档不在 PR 的 16 条成功记录内。须补齐慢档配置并验证三个矩阵项。[慢档调用](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/.github/workflows/merge-gates-slow.yml#L81-L88) · [CLI 拒绝条件](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/server/src/Infra/Migration/MigrationCommand.php#L395-L396)

上一轮点名的 #95、#121 冻结交集也仍有实际差异，包括工作流、`tools/pre-merge.sh`、迁移 CLI、`BizKernel.php`、`IdGeneratorGuard.php` 和 `PackageOps.php`。输入材料未给出这些变更的解冻或独立审定记录。此外，#165 与 #189 对同一契约生成文件的源哈希作了不同修改，两单修订后须按合并后的契约重新生成并验收。[上一轮冻结清单](</Users/supdger/agent-work/assistant/astra-final-merge-s1s2-1208/prior-astra-audit.md>) · [#165 生成物差异](</Users/supdger/agent-work/assistant/astra-final-merge-s1s2-1208/prs/pr-165.diff:80>)

### #188 · REJECT

游标已使用 HMAC-SHA256，解码时校验签名、有效期和请求范围，范围绑定用户、部门、筛选及页大小。打回依据是部门版本锁和合入兼容性。[游标校验](https://github.com/supdger/sandadmin/blob/4359b57c75fc69135f87c04d85e0014a632f263d/server/src/Infra/Db/Query/CursorCodec.php#L60-L97)

- **删除预检会把旧结果配上新版本。** `deleteCheck()` 取得含版本的预检结果后，在返回前又查询一次版本。另一位管理员若在两次读取之间完成编辑，确认页就可能携带编辑后的版本，随后删除通过版本检查。应直接返回 `$check->version`，并补双连接交错用例。另外，删除事务先检查部门非空，后比对版本，会让陈旧 `If-Match` 返回 `DEPT_NOT_EMPTY`，与约定的 `STALE_VERSION` 不符。[预检二次读取](https://github.com/supdger/sandadmin/blob/4359b57c75fc69135f87c04d85e0014a632f263d/server/src/Module/Org/DeptService.php#L182-L199) · [事务内检查顺序](https://github.com/supdger/sandadmin/blob/4359b57c75fc69135f87c04d85e0014a632f263d/server/src/Module/Org/DeptDeletion.php#L49-L69)
- **#189 和 #188 无法原样顺序合入。** 以共同基线 `d7ae54e4ccc039c4a02874abf29eec6f243cf3b5` 对两份固定 HEAD 做只读三方比对，27 个文件出现冲突标记，包括两份双库 `schema-contract.json`、生产代码 `NotificationRuntime.php`、迁移测试和契约生成物。须在修订后的 #189 上整合运行时与迁移清单、重新生成契约，并对组合提交重跑矩阵。[#189 通知运行时](https://github.com/supdger/sandadmin/blob/1ae07d5681caffc96814e791fccaba9725f10e2f/server/src/Module/Notification/NotificationRuntime.php) · [#188 同一文件](https://github.com/supdger/sandadmin/blob/4359b57c75fc69135f87c04d85e0014a632f263d/server/src/Module/Notification/NotificationRuntime.php)

模型实录：主审 `gpt-6.2-astra / high / openai`。子任务 `review165`、`review167_169`、`review170_172`、`review173_174`、`review188`、`ci_merge` 各自请求 `gpt-6.2-astra`、未显式指定档位，六项实际记录均为 `gpt-6.2-astra / low / openai`。

=== AUDIT REPORT END ===
=== RUN COMPLETE ===
