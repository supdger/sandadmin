你是 SandAdmin 1.x 的独立终审官（只读评审，严禁修改 `./repo`）。当前目录 `./repo` 已经 fetch 了最新 `origin/main` 和以下两个待终审候选 PR 分支：`pr-279`、`pr-280`。

请基于 `./repo` 的实际 `git diff origin/main...pr-<N>` 与源码逐一终审，重点核验上一轮 Sol 打回的阻断项是否全部真正闭环，并排查任何新引入的 P0/P1 安全、权限、双库兼容、并发或路径冲突（特别检查两张 PR 之间修改 `phpunit.xml.dist` / `merge-gates.yml` 是否有冲突，并给出正确合入顺序）：

1. **PR #279（MCP P0-A 共享契约与确定性预检引擎）**：
   - `ContractRegistry` 是否强制使用权威最新发布基线（禁止调用方覆盖历史、冷启动缺历史拒收），`BlueprintValidator` 是否已拦截多字段身份轮换与墓碑 ID 复用？
   - 敏感字段保护是否跨版本单调锁定 `secret_never`（改名或移除注释不降级、指标引用一律拒绝）？
   - 双库标识符正则是否严格拒绝末尾换行与超 63 字节，指标数值上限是否拒绝越界浮点与溢出？
   - `server/tests/Unit/Mcp/Contract/` 新增测试是否已正式纳入 `phpunit.xml.dist` 与快慢 CI 门禁？

2. **PR #280（MCP P0-B 本地开发 stdio MCP 与 Agent 引导包）**：
   - `EnvironmentGuard` 是否按宿主 Dotenv 语义正确识别 `APP_ENV = production` 等官方格式并保留进程环境生产否决（生产环境/发行标记均退出 69 且 stdout 为空）？
   - `DevWriteGuard` 是否统一目标复核、写入和账本更新的跨进程锁边界，并发写不同目标不再丢账本，已有文件缺少可信账本时拒写？
   - `SchemaInspector` 是否正确解析带 `ENGINE`/`COMMENT` 的 MySQL 建表语句（不漏报 `sand_system_role` 等表，不误报 `CREATE`/`ON` 为列），仍仅纯文本只读解析？
   - `server/tests/Unit/Mcp/Dev/` 5 个新增测试类是否已正式纳入 `phpunit.xml.dist` 与 CI 门禁？

## 输出格式硬要求
- **第一行必须严格输出** `MERGE_ORDER: <空格分隔的通过 PR 编号，按依赖合入顺序排列>`；若全部不通过则第一行输出 `MERGE_ORDER: NONE`。
- 只要某张 PR 本身无 P0/P1 且与主干及排在前面的通过 PR 无冲突，就放进 `MERGE_ORDER`，不要因另一张 PR 失败而连坐。
- 随后按 PR 分节，简洁列出通过理由或剩余阻断项（精确到文件路径、行号和最小验收条件）。
- 全程只读，保持 `./repo` 干净。
