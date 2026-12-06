# RESULT

这轮按仓库里的盲测流程做了第一次真实执行，但结果不能算正式通过：老板要求同一个目标会话兼任验收人和盲测 AI，不满足流程里的“全新会话”硬条款，所以记录如实判为“作废”。功能本身已经做出来并验证：个人消息列表接口接受 `keyword`，按标题前缀过滤直接通知和公告，页面有搜索框，后端/前端测试和浏览器真点都过。reviewer 第二轮独立核验已对两张单都给 PASS；两张 PR 已开成 ready 且不合并：记录 PR https://github.com/supdger/sandadmin/pull/158 ，文档缺口 PR https://github.com/supdger/sandadmin/pull/159 。剩余主要问题不是这段功能代码，而是目标 main 基线依赖审计已经红：`composer audit --locked` 和 `pnpm audit --audit-level=high` 都失败，且本轮白名单不许改锁文件，所以“所有检查全绿”这一条客观上达不到。

## 交付物与状态

| 项 | 状态 |
|---|---|
| 盲测记录 PR | #158，ready，未合并；记录文件 `.agents/records/ai-blind-test/2026-12-06-bt-01.md` |
| 文档缺口 PR | #159，ready，未合并；只改 `.agents/skills/sandadmin1x-ai-loop/references/ai-blind-test.md` 与 `contract/api-conventions.md` |
| 业务实现 PR | 未开。按老板要求，本盲测的业务 diff 只作证据归档，不作为业务改动单交付 |
| 证据包 | `evidence/BT-2026-12-06-01-evidence.tar.gz`，sha256 `9240fe18938e9fc70c8a9c3478ad0db3ff7ef9958f455a0562044751c903ac65` |
| 截图 | `shots/01-notifications-inbox.jpg`、`02-notifications-keyword.jpg`、`03-notifications-search-empty.jpg`、`04-notifications-cleared.jpg`，单张均小于 400 KB |
| 清理 | `blind-worktree` 已移除，本地临时分支 `blind/ai-first-1206` 已删除；业务实现未推远端 |

## 盲测执行结果

- 任务原文：给后台个人消息列表增加标题关键字筛选：接口接受 keyword 参数并按消息标题做前缀匹配，页面提供搜索输入，配套测试通过。
- 最终结果：作废，不宣称通过。
- 作废原因一：不是严格新开会话；这是老板本轮指定的工作方式，已如实记录，不用提示词补丁伪装通过。
- 作废原因二：冻结门禁含两项依赖审计，但目标 commit 在验收日已有新披露漏洞；白名单又不允许改 `composer.lock`、`package.json`、`pnpm-lock.yaml`，题目/门禁组合没有合规通过路径，属于出题缺陷。
- 越界文件：0。最终业务 diff 共 9 个文件，全部在冻结白名单内。
- 人工实现提示：0。另发生 2 次本机 Semi MCP 工具权限拒绝，不是实现提示，但已作为工具面事件记录。

## 功能验证证据

后端/前端功能证据已经完成：

- `server/tests/Unit/Module/Notification/NotificationHttpTest.php`：7/7 通过。
- `server tests/Integration/Module/Notification`：16/16 通过（使用既有 `sandadmin_itest` 测试库；未建库、未建表、未迁移）。
- `web/src/pages/personal/NotificationsPage.test.tsx`：6/6 通过。
- 浏览器真点 5/5 PASS，点测表在 `evidence/BT-2026-12-06-01/browser/click-test-table.md`：
  1. 打开消息页，默认列表可见；
  2. 输入「你的密码」，只保留标题前缀匹配项；
  3. 关键字写入 URL `kw`；
  4. 输入无匹配关键字出现搜索空态；
  5. 清空关键字恢复完整列表。

## 冻结门禁结果

| 命令 | 退出码 |
|---|---:|
| `php tools/contract-build --check` | 0 |
| `cd server && vendor/bin/phpunit --testsuite unit` | 0 |
| `cd server && SAND_TEST_DB_URL=pgsql://supdger@127.0.0.1:5432/sandadmin_itest vendor/bin/phpunit tests/Integration/Module/Notification` | 0 |
| `cd web && pnpm typecheck` | 0 |
| `cd web && pnpm lint` | 0 |
| `cd web && pnpm test` | 0 |
| `tools/pre-merge.sh --fast` | 0 |
| `cd server && composer audit --locked` | 1 |
| `cd web && pnpm audit --audit-level=high` | 1 |

说明：本机 PHP 默认 `memory_limit=128M` 会让 PHPStan 崩溃；未改仓库工具，只用本地 `PHP_INI_SCAN_DIR` 追加 `memory_limit=1G` 后跑通。初次 evidence 保留在 `evidence/BT-2026-12-06-01/gates-initial-environment/`。

## PR 检查结果

- 两张 PR 本地 `tools/pre-merge.sh --fast`：均退出码 0。
- GitHub CI 上 phpunit、phpstan、security-regression、PostgreSQL/MySQL 集成均见通过；`dependency-audit` 固定失败，原因是 main 基线锁文件里的依赖漏洞，不是这两张文档/记录 PR 引入。
- #159 的一次 pre-merge CI 曾失败于既有 `IconPicker.test.tsx`/Semi tooltip 的未处理异步错误，复跑后同内容已通过；这个现象本身是测试稳定性风险，需另行处理。
- 因 dependency-audit 不可能在本轮合规修绿，两张 PR 按规矩停在 PR，状态为“待老板批准收费核验后合并/或另行决定”。

## token 基线

来源：`~/.local/share/devin/cli/sessions.db` 的 `message_nodes.chat_message.metadata.metrics`，隔离点 `row_id > 464398`，截止 `row_id <= 464961`。

- input（非缓存）：413,692
- output：49,855
- cache：15,274,304（cache_read 15,274,304，cache_creation 0）
- total：15,737,851（context_input 15,687,996 + output）

口径：sessions 森林会把同一 `message_id` 复制成兄弟节点；成本数字按唯一 `message_id` 去重（128 条），未去重累计值只保留在证据包 `token-stats.json` 作审计痕迹。

这轮不是严格新会话，且长上下文反复进入模型输入，所以该数字只能当首次参考基线，不能当有效通过成本。

## Semi MCP 调用记录

- `mcp_read_resource semi://components`：成功，返回 Semi 组件列表。
- `mcp_read_resource semi://components/input`：成功，但返回的仍是组件列表，不是 Input 文档。
- `mcp_call_tool semi.get_semi_document(Input, 2.104.0)`：被本机工具权限拒绝。
- `mcp_call_tool semi.get_component_file_list(Input, 2.104.0)`：被本机工具权限拒绝。
- 因组件文档工具不可用，前端写法改用仓内既有 Semi Input 搜索模式对照实现；该限制已写入盲测记录。

## 发现的说明文件缺口（已由 #159 修文档）

1. 盲测流程没写记录正文和证据包的固定归档位置；且根 `/docs/` 被 `.gitignore` 忽略，不能作为记录目录。
2. 冻结白名单规则没提醒：契约题要覆盖 contract-build 重发的全部机械产物；依赖审计红或锁文件不可改时题目不可通过。
3. MCP 工具面冻结前没有要求只读冒烟调用，导致“工具列出”和“实际可用”不一致。
4. query 参数目前不在 contract-build 机械消费面里；新增 query 参数时后端校验、前端类型、mock/测试的同步责任没有写清。

## 与老板已定事项的冲突/限制

- 老板要求“所有必需检查（含 dependency-audit）全绿”，但当前 main 基线 dependency-audit 已红；本轮任务又禁止扩大范围改依赖锁文件，所以无法满足。已停在 PR，未合并。
- 老板要求“不建库、不建表、不迁移”：已遵守，使用既有测试库执行集成测试。
- 未碰 #147/#148/#149/#95/#121 及其路径。
- 未写登录、会话、权限、令牌、钱、审批、审计、数据隔离、框架内核和运行时代码。

## 待申请收费模型

1. 依赖漏洞升级影响评估与修复审阅：`phpmailer/phpmailer`、`dompurify`、`cross-spawn` 链涉及安全与发版供应链，建议用收费强模型做 1–2 次影响评估和升级 PR 审阅。
2. 正式“全新会话”复测前的评审：若要严格满足流程，应另开真正新会话；可继续用免费模型执行，但验收人复核和审计建议用收费模型 1 次。
3. 本轮未写核心功能代码，无登录/权限/钱/审批/审计/内核类待申请项。

## reviewer 独立核验

reviewer 子代理第一轮对两张 PR 均给 REJECT，指出记录模板字段、token 重复计费、白名单隔离表述和文档事实表述问题；已逐条返工并推送。第二轮复核结果：

- PR #158：PASS
- PR #159：PASS

复核确认：两张 PR 文件范围正确；token 去重数字与 sessions.db 独立重算一致；证据包 sha256 与重算一致；`/docs/` 忽略、query parameters 只解析不生成类型、`server/config/` 机械产物等文档事实表述均正确。

=== RUN COMPLETE ===
