# MCP P0 双核心 PR #279/#280 Sol 终审与合入主干结果（第 83 批）

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: NONE

### PR #279（`4bea02f`）

- **P1 · 冷启动仍会接受旧签名快照。** `server/app/Mcp/Contract/SignedContractHistory.php:31–75` 校验快照内部的签名、摘要和序号，但没有独立可信的最新检查点。完整旧快照仍可通过，`ContractRegistry.php:98–120` 会采用过期基线，甚至把已发布模块当作首次发布。**最低验收**是冷启动拒绝完整旧快照和发布前的旧空快照，并接受与独立可信检查点一致的最新快照。
- **P1 · 签名历史未逐版校验。** `server/app/Mcp/Contract/SignedContractHistory.php:172–214` 只核对条目完整性和文档身份，`ContractRegistry.php:124–136` 只验证最新基线到候选版本的演进。历史中间版本若已换掉字段 ID、清除墓碑或降级 `secret_never`，冷启动不会发现。**最低验收**是逐份校验原始 JSON、逐对校验相邻版本，并用有效签名覆盖上述三类非法演进的拒绝回归。
- **已核对** `$publishedBaseline` 仅作一致性断言。缺清单、坏签名、摘要不符、清单内乱序和断档均有拒绝路径。直接演进的字段 ID、墓碑、`secret_never`、63 字节数据库标识符及数值溢出检查均保留，契约测试已纳入 PHPUnit 和快慢 CI。

### PR #280（`52dfb53`）

- **P1 · 最后一次复核与落盘之间仍有竞态。** `server/app/Mcp/Dev/DevWriteGuard.php:269–343` 复核后按路径提交。已有目标可被 `rename()` 无条件替换，新目标的 `link()` 失败后也可回退到 `rename()`。现有测试只在调用写入前改变文件或目录。**最低验收**是最终提交受已核验的目录身份和目标状态约束，并用确定性回归覆盖最后一次复核后的人工保存、删除及父目录替换，证明不会覆盖、重建或越界。 [PHP `rename()` 手册](https://www.php.net/manual/en/function.rename.php)
- **P1 · 锁内仍可能漏掉同目录同号迁移。** `server/app/Mcp/Dev/DevWriteGuard.php:384–395` 把目录路径直接拼入 `glob()`。路径含方括号等模式字符时，扫描可能漏掉已有升级文件，扫描错误也会被当作空目录。**最低验收**是在锁内按字面枚举目标目录，扫描失败即拒写，并验证带方括号的仓库路径下同号不同名升级文件只能写入一份。 [PHP `glob()` 手册](https://www.php.net/manual/en/function.glob.php)
- **P1 · 仍有两个凭据输出路径。** `server/app/Mcp/Dev/ProjectInspector.php:54–89` 会返回规范化后的未知 `DB_TYPE`，包括变量展开得到的敏感值。`server/app/Mcp/Dev/ResourceRegistry.php:53–78` 会跟随公开资源路径的符号链接并返回文件内容。**最低验收**是数据库类型只返回固定枚举，资源读取拒绝链接、越界及读取期间的身份变化，并以假凭据断言响应和错误均无泄漏。
- **已核对** 登记与提交共用 `GeneratedZonePolicy`，stdio 只暴露三个只读工具。`server/tests/Unit/Mcp/Dev/EnvironmentGuardTest.php:148–159` 已覆盖生产标记与畸形 `.env` 共存，断言退出码 `69`、stdout 为空。
- **合并冲突已确认。** 只读三方检查在 `.github/workflows/merge-gates.yml:129–144` 和 `server/plugin/sandadmin/phpunit.xml.dist:10–13` 发现冲突。**最低验收**是合并结果保留两组测试目录和两组快门禁步骤，并在合并候选上验证测试发现与执行。

基线为 `origin/main` 的 `0f5b310`。两份指定 diff 的空白检查及全部 42 个新增 PHP 文件和入口的语法检查通过，`./repo` 工作树保持干净。本地缺少 PHPUnit 依赖，本轮未运行 PHPUnit 或核验远端 CI 运行结果。

模型记录为主 Agent `gpt-6.2-sol / high / openai`。子任务 `gpt61solhigh__pr279`、`gpt61solhigh__pr280` 均请求 `gpt-6.1-sol / high`，实际均为 `gpt-6.1-sol / high / openai`。
=== RUN COMPLETE ===
