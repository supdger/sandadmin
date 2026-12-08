# 存量自增表切换应用发号签核门禁

`LegacyIdPolicy` 的缺省模式是 `compat`：不改变 PostgreSQL 默认自增/identity 行为，也只保留既有 MySQL 兼容写点（用户导出文件、安装包文件、登录会话、用户导出任务）显式雪花发号。`leased` 不是“配一个字符串就启用”，必须由启动门禁在同一进程中一次性装配；运行期不能热替换。

## 启用前必须同时具备的证据

`DB_LEGACY_SNOWFLAKE_EVIDENCE` 使用分号分隔字段：

```text
target=sha256:<64hex>;release=<迁移发行版>;floor=<正十进制>;writers=sha256:<64hex>;drain=sha256:<64hex>;recovery=<恢复引用>;approval=<签核引用>
```

启动时逐项强绑定，任一不一致即拒绝启动：

- `target`：当前物理写库摘要。PostgreSQL 绑定 `system_identifier + current_database + public schema`，MySQL 绑定 `@@server_uuid + DATABASE()`；摘要不含口令或连接串。
- `release`：当前仓迁移文件头中的最新 `release_version`。
- `floor`：与 `DB_LEGACY_SNOWFLAKE_FLOOR` 完全相同；新号未超过该下界时写入失败，不循环取号等待越界。
- `writers`：`server/database/id-strategy.json` 中本期受控表与延期 `task_run` 的 writer 清单 canonical JSON 摘要；增加、删除或改名 writer 后旧签核自动失效。
- `drain`：`DB_LEGACY_SNOWFLAKE_DRAIN_FILE` 指向的旧 writer 排干证明文件字节摘要。
- `recovery` / `approval`：恢复凭据和签核记录引用；只保存引用，不保存密钥材料。

排干证明必须使用 version 2 JSON。它不只是“已停止”的陈述，还把同一审批中的恢复、签核、writer 停止记录和每张表的水位绑定到同一文件：

```json
{
  "version": 2,
  "target": "sha256:<同 evidence.target>",
  "release": "<同 evidence.release>",
  "floor": "<同 evidence.floor>",
  "writers": "sha256:<同 evidence.writers>",
  "recovery": "<同 evidence.recovery>",
  "approval": "<同 evidence.approval>",
  "observed_epoch_seconds": 1780000000,
  "drained_epoch_seconds": 1780000001,
  "writer_shutdown": {
    "reference": "writer-shutdown-001",
    "writers": "sha256:<同 evidence.writers>",
    "stopped_epoch_seconds": 1780000001
  },
  "tables": {
    "sand_system_file": {"max_id": "42", "next_value": "43", "writer_count": 3}
  }
}
```

`tables` 必须恰好覆盖本期受控表和延期 `task_run`；每表 `max_id` 与 `next_value` 都不得超过签核 `floor`，`writer_count` 必须与仓内 writer 清单一致。`writer_shutdown.reference` 指向停止或隔离旧 writer 的独立运维记录，`recovery`/`approval` 必须与 evidence 完全相同，防止把不同审批下的碎片拼成一次切换。证明文件本身应由切换 runbook 依据真实观测生成并随签核归档；不要把数据库口令、witness 私钥或审批密钥写入该文件。

启动门禁还会在当前物理库实读每张表的 `max_id` 和数据库下一个默认值：尚未出现越 `floor` 新号的受控表必须和排干观测逐字一致；已经出现越 `floor` 新号说明该表完成首次切换，允许重启继续使用同一签核。`task_run` 本期仍走数据库默认取号，水位允许从排干点继续前进，但任何时候都不得超过 `floor`；超过即拒绝启动，防止延期表悄悄侵入切换边界。

## 受控范围

本期 `leased` 只覆盖：

- `sand_system_file`
- `sand_system_session`
- `sand_system_lifecycle_request`
- `sand_system_audit_log`
- `sand_system_idempotency_key`

`sand_system_task_run` 必须继续留在延期集合。除既有 `UserService::export` MySQL 兼容写点外，其余任务 writer 不允许显式发号；任何 `DB_LEGACY_SNOWFLAKE_TASK_RUN` 真值配置都会拒绝启动。

## compat 行为口径

`compat` 下：

- PostgreSQL 全部受控表继续数据库默认取号；
- MySQL 只保留上述四个既有显式雪花写点；
- `PdoFileRepository::insert`、`PdoCleanupQueue::enqueue`、`PdoTaskStore::insert` 等其余 writer 继续数据库默认取号；
- 未知 writer 无论模式都会冻结写入，防止绕过 `id-strategy.json` 登记。

## 运维步骤边界

1. 先在目标库完成备份/恢复演练并记录 `recovery` 引用。
2. 停止或隔离旧 writer，生成排干证明。
3. 由发布签核记录把目标库、发行版、floor、writer 清单和排干证明放在同一审批中，得到 `approval` 引用。
4. 配置 `DB_LEGACY_SNOWFLAKE_MODE=leased`、floor、evidence 与 drain 文件后启动；启动失败必须回退配置并重新签核，不能跳过校验。
5. 切回 `compat` 前必须先停新 writer。PostgreSQL 序列不因显式雪花自动前移，MySQL 下一个自增值可能随显式大值前进；两者都必须用测试库验证默认取号不撞已提交行，不能把重置序列或改现存 id 当回退手段。
