# Astra 三稿吸收结果（2026-12-02）

授权边界内目标已收口：三稿对比里不需要建库的吸收项已进 `supdger/sandadmin` main，对应 PR #152、#153、#155 都已合并。8.1-F1 和 8.3-6 依赖尚不存在的审批单/提醒链，按老板规矩本轮没有硬做，只在下面留下可审计方案。reviewer 对三张 PR 的独立核验均为 PASS；这些条目页面无关，product-check 不适用，第一关用真实目标测试、CI 与浏览器点开检查页证据记录。还剩审批专项实施、首次真实 AI 盲测，以及 X2 文档口径修正单。

## 一、输入与边界

- 输入：`~/agent-work/assistant/astra-absorb-1x-1202/RESULT.md`；其中建议吸收 5 条：8.1-F1、8.1-A1、8.1-F4、8.3-1、8.3-6。
- 仓库：`supdger/sandadmin`，目标分支 `main`；本轮合并后远端 main 顶部为 `250b815 Merge pull request #155`。
- 边界：未建库、未新增迁移、未改编号表；未碰 pet_retail/进销存；未使用 Cursor、云端或充值。
- 前端边界：三张 PR 均无前端改动，因此没有调用本机 Semi MCP；调用记录为“未调用，原因：无前端改动”。

## 二、条目收口总表

| 上游条目 | 本轮处置 | PR / 状态 | 结论 |
|---|---|---|---|
| 8.1-F4 新开会话 AI 盲测 | 已落地为仓库流程、模板、发布清单入口和静态契约测试 | PR #152，已合并 | 吸收完成；首次真实盲测仍待触发 |
| 8.3-1 审计 changes 个人信息 | 已落地统一的 `AuditChangeRedactor` 并接入三个审计 writer | PR #153，已合并 | 吸收完成；历史审计不回写 |
| 8.1-A1 幂等留存与重放 | 已落地通用幂等留存期：默认 96 小时、硬下限 72 小时、旧行兜底 | PR #155，已合并 | 通用前置部分吸收完成；审批按单号查回执仍待审批专项 |
| 8.1-F1 执行中崩溃收尾 | 依赖审批单表、状态机、租约、回执和回收审计，会牵动建库 | 无 PR | 本轮只出审计方案，未实施 |
| 8.3-6 审批提醒 | 依赖审批单 pending/到期时间、审批权限判定、outbox relay 与邮件装配 | 无 PR | 本轮只出审计方案，未实施 |

## 三、已合并改动单

### PR #152：AI 全新会话盲测机制（8.1-F4）

- 链接：https://github.com/supdger/sandadmin/pull/152
- 状态：已合并；merge commit `622a01ba0c886eefdfb2389336932c82e223ed19`。
- 范围：`.agents/skills/sandadmin1x-ai-loop/` 新增盲测流程与记录模板，`RELEASE-CHECKLIST.md` 增加条件触入口，`server/tests/Unit/Docs/AiLoopBlindTest.php` 增加静态契约测试；共 6 个文件、334 行新增，未改业务后端、前端、迁移或编号表。
- 关键口径：新开会话；初始输入限 `AGENTS.md`、`.agents/skills/`、开发期 MCP 和一句任务目标；不给路径提示、私有 runbook、外部记忆或人工答疑；白名单只作裁判口径；失败修规范/工具后重开全新会话，不用提示词补丁冒充通过。
- reviewer 独立核验：PASS。目标测试实跑 `OK (5 tests, 74 assertions)`；命名自查 code/notes/terms 无 FAIL；未发现密钥或 token。
- GitHub 检查：`dependency-audit`、`phpunit`、`phpstan`、`security-regression`、`postgres-integration-pg15`、`postgres-integration-pg17`、`mysql-integration-mysql8.4`、`快档：pre-merge --fast` 全部通过。
- 残留：本 PR 只证明“盲测机制已入仓”，不包含一次真实全新 AI 会话盲测；首次触发或发布候选时仍需实跑并产生 token 基线。

### PR #153：审计 changes 个人信息脱敏（8.3-1）

- 链接：https://github.com/supdger/sandadmin/pull/153
- 状态：已合并；merge commit `1aa2ba6de842b93fc467d006fdbfc669df3887ac`。
- 范围：新增 `server/src/Domain/Audit/AuditChangeRedactor.php`，统一接入 `OrgAudit`、`AnnouncementAuditWriter`、`PackageTrustAudit`；新增安全说明文档和单元/集成断言；共 9 个文件、773 行新增、3 行删除，未改迁移或编号表。
- 关键口径：用户目标的 `nickname/name/email/phone` 在 `changes` 中替换为 `[已脱敏]`；口令/密钥类键任意模块脱敏；部门、岗位、角色、字典等非用户 `name` 不脱敏；`null` 与 diff 形状保留。
- reviewer 独立核验：PASS。目标测试实跑 `OK (20 tests, 392 assertions)`；三个 writer 均经过 redactor；`grep` 只发现这三处审计写入点；命名自查 code/notes/terms 无 FAIL；未发现真实密钥或 token。
- GitHub 检查：`dependency-audit`、`phpunit`、`phpstan`、`security-regression`、`postgres-integration-pg15`、`postgres-integration-pg17`、`mysql-integration-mysql8.4`、`快档：pre-merge --fast` 全部通过。
- 残留：redactor 处理当前字段级扁平 `changes`，不递归嵌套结构；`mobile`、`username` 等未来别名未纳入；`actor_name/action_text/target_label` 属安全审计证据链字段，按合法留存例外保留，历史审计行不回写。

### PR #155：幂等回执留存超过审批等待窗口（8.1-A1 通用部分）

- 链接：https://github.com/supdger/sandadmin/pull/155
- 状态：已合并；merge commit `250b815a5957cd6f27a86cbdc482629ab7e4242f`。
- 范围：`contract/api-conventions.md`、`IdempotencyStore` 接口、PDO/DBAL 两种实现和集成测试辅助；共 7 个文件、222 行新增、24 行删除，未改迁移、编号表、审批状态机或前端。
- 关键口径：`MIN_RETENTION_HOURS = 72`，`DEFAULT_RETENTION_HOURS = 96`；构造器注入小于 72 小时会抛 `InvalidArgumentException`；新行按留存期写 `expire_time`；升级前按 24 小时写入的旧行，只有 `expire_time` 到期且 `create_time` 满 72 小时才清理。
- 契约补充：响应丢失或结果拿不准时，不得换键或改参数盲目重试；审批单按单号查回执明确属于后续审批专项。
- reviewer 独立核验：PASS。PG15/PG17/MySQL 8.4 集成日志均执行 246 个 integration 测试并覆盖新增用例；`dependency-audit`、`phpunit`、`phpstan`、`security-regression`、`快档：pre-merge --fast` 全部通过；命名自查无 FAIL；未发现密钥或 token。
- 残留：审批单按单号查回执仍未实现；清理是读取同 user/key 时的懒清理，未被读取的过期行可能物理残留更久；PG/MySQL integration check 本轮真实运行且全绿，但是否登记为分支保护必过项需另行核对仓库设置。

## 四、三关验收记录

| 改动单 | 第一关：真实执行与截图 | 第二关：reviewer 独立核验 | 第三关：product-check |
|---|---|---|---|
| PR #152 | 页面无关；按真实目标测试、GitHub CI 和浏览器打开检查页记录。目标测试 `OK (5 tests, 74 assertions)`；截图 `shots/pr152-checks.webp` | PASS，证据见上节 | 不适用（页面无关） |
| PR #153 | 页面无关；按真实目标测试、GitHub CI 和浏览器打开检查页记录。目标测试 `OK (20 tests, 392 assertions)`；截图 `shots/pr153-checks.webp` | PASS，证据见上节 | 不适用（页面无关） |
| PR #155 | 页面无关；按真实 CI 集成测试、GitHub 检查页点开 merge-gates 详情和截图记录。PG15/PG17/MySQL8.4 均为 246 个 integration 测试通过；截图 `shots/pr155-checks.webp`、`shots/pr155-checks-expanded.webp` | PASS，证据见上节 | 不适用（页面无关） |

截图文件大小均小于 400 KB：`pr152-checks.webp` 159K，`pr153-checks.webp` 157K，`pr155-checks.webp` 160K，`pr155-checks-expanded.webp` 209K。截图为 GitHub 检查证据，不声称点击了业务界面；本轮没有页面改动可点。

## 五、只出方案、等审批专项审计的条目

### 8.1-F1：审批单进入 `approved_executing` 后进程崩溃的收尾

**本轮不能实施的原因**：该能力依赖尚未存在的审批单表、八态状态机、执行租约/心跳、执行回执和回收审计。现行 main 的迁移与 OpenAPI 中没有审批单对象，`approved_executing` 只出现在技术方案中；落地必须同步建表、加索引、实现状态机和回收任务，已牵动建库。现有 `sand_system_task_run` 虽有租约，但当前 `PdoTaskStore` 会把租约过期任务重新认领并增加 `attempt`，直接套用会变成自动重试，正好违反本条要求。

**后续最小落地切片**：

1. 文档切片：审批专项先在技术方案 §6.4、验收 §6.5、定时任务 §9.5 写清执行租约、超时回收、人工重试和“先查回执”顺序；审批功能进仓时同步到契约，不在审批对象存在前伪造仓库接口文档。
2. 状态机/任务切片：批准执行开始时原子写入 `approved_executing`、`locked_by`、`lease_expire_time`，执行中心跳续租。业务成功写入、`approved_executing → succeeded`、单号回执和安全审计必须在同一事务内完成，状态更新带原租约属主条件；对外副作用只经 outbox。独立回收任务只扫描 `approved_executing` 且租约已过期的单，先按单号查执行回执：已有成功回执则校正为 `succeeded`；无成功回执才原子转 `exec_failed`，不执行单内改动、不重新入队。之后是否重试由人按现有规则决定，并重新校验双方权限、数据版本和验证器条件。
3. 测试切片：状态机单测覆盖合法/非法迁移；PG/MySQL 集成测试模拟执行进程崩溃、租约过期、多个回收器并发只收敛一次；断言回收后不自动执行、不丢审计、查询接口能拿到白话失败原因；补“已有成功回执不得误转失败”和“人工重试仍受权限/版本/验证器约束”用例。

**审计重点**：租约到期与心跳续租是否竞态安全；执行成功收尾是否同事务落回执；回收器是否只改状态、绝不执行业务；是否存在借通用任务队列自动重领导致的隐形重试；回收和人工重试是否都进入安全审计。

**明确禁止**：禁止自动重试审批执行；禁止结果拿不准时换幂等键、改参数或盲目重做；禁止回收任务执行单内业务改动；禁止本轮为凑能力新建审批表、假状态机或假回收任务。

### 8.3-6：审批提醒

**本轮不能实施的原因**：触发源依赖尚未存在的审批单 `pending` 状态、到期时间和审批权限判定；发送侧还依赖方案中的 outbox、outbox relay 与邮件发送装配。现行 main 只有站内个人消息表 `sand_system_notification`，宿主源码未见可用 outbox 表/relay/发信实现；落地至少要先有审批单对象和可靠外发通道，并可能需要提醒去重状态或 outbox 幂等键设计。

**后续最小落地切片**：

1. 文档切片：审批专项在技术方案 §6.4 和产品稿 3.7 写清两类触发：新待批单产生、待批单离过期不到 2 小时；写清收件人按“当前有效且真正可审批的人”计算、提醒去重口径、邮件内容白名单，以及审批代理/转交明确归工作流插件，不进框架。
2. 状态机/任务切片：审批单创建时在同一事务写入 outbox 提醒事件；定时扫描 `pending` 且进入过期前 2 小时窗口的单，用确定性幂等键或单上提醒标记防止重复轰炸。outbox relay 渲染固定邮件模板后发往有效审批人邮箱；投递失败按 outbox 重试/死信语义处理，不阻塞审批单创建。邮件内容只放系统模板摘要、单号、提交/到期时间和后台处理链接，不放参数原文。
3. 测试切片：单测覆盖收件人过滤、2 小时边界和模板白名单；PG/MySQL 集成测试覆盖审批创建与 outbox 事件同事务、重复扫描不重复投递；worker 测试覆盖失败重试/死信；静态或快照测试断言渲染邮件不含参数快照、密文、密钥、手机号邮箱原文或 AI 自写说明；另测框架内不出现代理/转交对象。

**审计重点**：收件人是否确为当前有效审批人，停用、冻结、撤权账号不得收到提醒；邮件是否夹带参数原文、敏感明文、密文或 AI 自述；提醒是否至少一次但不刷屏，outbox 断连/死信是否有告警；还要核对该邮件被明确归类为高危审批安全提醒，而不是产品稿中排除的日常办公外部通知，若审计不认这个归类，应先补产品/老板拍板。

**明确禁止**：邮件不得带参数原文、秘密值或一键批准/拒绝动作，审批仍必须进后台过验证器；禁止绕过 outbox 在请求路径同步发信；禁止把审批代理人、转交、代理审批做进框架核心；禁止用可选工作流插件顶替框架自己的待确认提醒。

## 六、不吸收与后续项

- 8.1-F5 不吸收：给每张表加租户号、删除时间拼唯一键与老板/总监既定规则冲突；现行方案已有“租户号拒收默认值”的正确部分。
- 8.1-C1 不吸收：契约改用 PHP 类会违背 OpenAPI 唯一契约来源的定案。
- 其他被判为“现行已有”的 10 条未重复实施。
- X2 附带发现：设计清单 X2 与现行方案 §7.4 的审计写入口径矛盾，本轮未实施，因为它不在 5 条能力吸收清单内，修正的是审计口径而非新增能力；建议列为高优先级后续文档修正单，避免后续按错误口径把符合方案 §7.4 的稿子打回。
- 首次真实 AI 会话盲测尚未执行；PR #152 只是把验收机制纳入仓库，触发条件到来时必须新开会话实跑并归档 token 基线。

## 七、仓库与卫生确认

- 远端 main 已核对到 `250b815 Merge pull request #155`。
- 本轮未建库、未新增迁移、未改编号表、未碰 pet_retail/进销存、未使用 Cursor/云端/充值。
- 三张 PR 的 diff 均未发现密码、token、Key 或 `.env` 类敏感内容。
- 本文件为任务交付记录，不属于仓库内容。
