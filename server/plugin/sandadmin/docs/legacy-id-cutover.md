# 存量自增表切换应用发号签核门禁

`LegacyIdPolicy` 的缺省模式是 `compat`：不改变 PostgreSQL 默认自增/identity 行为，也只保留既有 MySQL 兼容写点（用户导出文件、安装包文件、登录会话、用户导出任务）显式雪花发号。`leased` 不是“配一个字符串就启用”，必须由启动门禁在同一进程中一次性装配；运行期不能热替换。

## 启用前必须同时具备的证据

`DB_LEGACY_SNOWFLAKE_EVIDENCE` 使用分号分隔字段：

```text
target=sha256:<64hex>;release=<迁移发行版>;floor=<正十进制>;writers=sha256:<64hex>;drain=sha256:<64hex>;recovery=<恢复引用>;approval=<签核引用>
```

启动时逐项强绑定，任一不一致即拒绝启动：

- `target`：当前物理写库摘要。PostgreSQL 绑定 `system_identifier + current_database + public schema + 写库/副本状态`；物理复制共用 system_identifier，因此连到只读副本时摘要会变化并拒绝启动。MySQL 绑定 `@@server_uuid + DATABASE()`；摘要不含口令或连接串。
- `release`：当前仓迁移文件头中的最新 `release_version`。
- `floor`：与 `DB_LEGACY_SNOWFLAKE_FLOOR` 完全相同；新号未超过该下界时写入失败，不循环取号等待越界。
- `writers`：`server/plugin/sandadmin/database/id-strategy.json` 中本期受控表与延期 `task_run` 的 writer 清单 canonical JSON 摘要；增加、删除或改名 writer 后旧签核自动失效。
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

启动门禁还会在当前物理库实读每张表的 `max_id` 和数据库下一个默认值。首次启动时，受控表必须和排干观测逐字一致；核对通过后，门禁把同一 `target/release/floor/writers/drain/recovery/approval` 绑定写入目标库 `sand_system_setting` 的 `id.legacy_cutover` 登记，且只许插入不许覆盖。后续重启必须读到同一张登记才允许受控表 `max_id` 已被新雪花推高；没有登记时，任何水位漂移都按旧 writer 晚到或库回档处理并拒绝启动。PostgreSQL identity 不会被显式雪花推进，因此激活后仍逐字比较序列值，能继续发现绕过门禁的默认写；MySQL `auto_increment` 会被显式大 id 推进，不作同样推断。

`task_run` 本期没有切换：默认取号和既有 MySQL 用户导出雪花写点都允许继续前进，因此它的实读水位只参与首次排干证明，不作为后续重启的 floor 边界。该口径避免把明确保留的 MySQL 导出 writer 误判为未授权写入。

MySQL 水位读取会在探测会话内临时设置 `information_schema_stats_expiry=0`，读取后恢复原会话值，避免 `information_schema.TABLES.AUTO_INCREMENT` 统计缓存把刚推进的水位读旧。

## PostgreSQL 运行角色最小授权

`pg_control_system()` 与普通序列直读默认不对应用角色开放。leased 部署前必须用运维账号预检并授予窄权限；集成测试用非超级用户验证了以下口径：

```sql
GRANT EXECUTE ON FUNCTION pg_catalog.pg_control_system() TO <运行角色>;
GRANT SELECT ON sand_system_file, sand_system_session, sand_system_lifecycle_request,
    sand_system_audit_log, sand_system_idempotency_key, sand_system_task_run TO <运行角色>;
GRANT SELECT ON SEQUENCE sand_system_file_id_seq, sand_system_session_id_seq,
    sand_system_lifecycle_request_id_seq, sand_system_audit_log_id_seq,
    sand_system_idempotency_key_id_seq, sand_system_task_run_id_seq TO <运行角色>;
GRANT SELECT, INSERT ON sand_system_setting TO <运行角色>;
```

`sand_system_setting` 只需要查询和插入首次激活登记；冲突路径是 `DO NOTHING`/`INSERT IGNORE`，不需要 UPDATE。授权缺失时启动失败是预期行为；不要为绕过门禁改用超级用户。

## CLI 与后台进程

`server/plugin/sandadmin/bin/task-dispatch.php` 打开任务 PDO 后立即装配同一不可变策略；`tools/package-ops` 打开包数据库连接后也走同一启动门禁。 leased 证据、floor 与 drain 文件因此必须对 Web 进程、任务 CLI 和包运维 CLI 使用同一套环境值；任何入口缺证据或连到不同物理库都会拒绝启动，而不是退回 compat 静默写号。

纯运维 CLI 不占发号节点，禁止通过会话锁绕过租约与见证挂载独立发号器；需要显式发号的 writer 必须通过统一的 `LeasedSnowflake` 租约许可交接启用。未挂载合法租约的命令调用发号直接拒绝。

### leased 宿主不能变更插件

插件变更要先写一条 `sand_system_lifecycle_request` 申请单，`leased` 下该表必须用许可发号，而运维 CLI 没有许可。因此 1.0 在 `leased` 宿主上执行 `tools/package-ops` 的 `install`、`install-enable`、`upgrade`、`enable`、`disable`、`uninstall`，会在连接数据库和暂存安装包之前退出，退出码 1，错误码 `PLUGIN_OPERATION_FORBIDDEN`，插件文件、插件登记和申请单都不变。网页写通道同样关闭，所以这类宿主目前没有插件变更入口。

- 切换到 `leased` 之前，先把需要的插件装好并调到目标启停状态。
- `check`、`status`、`recover`、`claim` 不新建申请单，不受这条限制；`trust-add` 要写审计行，仍会因没有许可而失败。
- 已切换的宿主不要为了变更插件临时改回 `compat`：受控表一旦在此期间写入，原签核证据即失效，必须按下文“运维步骤边界”第 5、6 步重新签核。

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
5. 切回 `compat` 前必须先停新 writer。`floor` 只在 `leased` 下约束受控表，不会阻断 compat 的既有 MySQL 雪花写点。PostgreSQL 序列不因显式雪花自动前移，MySQL 下一个自增值可能随显式大值前进；两者都必须用测试库验证默认取号不撞已提交行，不能把重置序列或改现存 id 当回退手段。
6. 同一证据回切 leased 只适用于 compat 期间受控表没有发生任何写入的演习式回退：PostgreSQL 会用 identity 序列逐字复核，序列已推进即拒绝；MySQL `auto_increment` 无法可靠区分 leased 大 id 与 compat 后续默认写，运维上必须把 compat 期间的任何受控表写入都视为旧证据失效。发生写入后必须重新停 writer、生成新排干证明和签核证据，并按 runbook 明确退役旧登记；缺失登记后的首次启动仍按新证明逐字复核，不靠大 id 猜测已切换。
